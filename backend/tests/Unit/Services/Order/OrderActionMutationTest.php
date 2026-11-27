<?php

use App\Models\Chain;
use App\Models\Order;
use App\Services\Notification\SystemAlert;
use App\Services\Order\Action;
use App\Services\Order\Utils\ChainVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;
use Tests\Traits\GeneratesCertChains;

uses(TestCase::class, RefreshDatabase::class, GeneratesCertChains::class);

function invokeIntermediateChainGuard(Order $order, array &$data): bool
{
    $method = new ReflectionMethod(Action::class, 'guardIntermediateChain');

    return (bool) $method->invokeArgs(app(Action::class), [$order, &$data]);
}

function mutationProbeOrder(int $id = 123): Order
{
    $order = new Order;
    $order->setAttribute('id', $id);

    return $order;
}

test('证书链门禁任一必需字段为空时立即返回', function (array $data) {
    $verifier = Mockery::mock(ChainVerifier::class);
    $verifier->shouldNotReceive('verifyIssued');
    app()->instance(ChainVerifier::class, $verifier);
    $original = $data;

    $replaceChain = invokeIntermediateChainGuard(mutationProbeOrder(), $data);

    expect($replaceChain)->toBeFalse()
        ->and($data)->toBe($original);
})->with([
    '缺 leaf' => [['cert' => '', 'intermediate_cert' => 'ca', 'issuer' => 'issuer']],
    '缺 intermediate' => [['cert' => 'leaf', 'intermediate_cert' => '', 'issuer' => 'issuer']],
    '缺 issuer' => [['cert' => 'leaf', 'intermediate_cert' => 'ca', 'issuer' => '']],
]);

test('证书链门禁中间证书为空白时移除该字段且不验签', function () {
    $verifier = Mockery::mock(ChainVerifier::class);
    $verifier->shouldNotReceive('verifyIssued');
    app()->instance(ChainVerifier::class, $verifier);
    $data = [
        'cert' => 'leaf',
        'intermediate_cert' => "  \r\n\t ",
        'issuer' => 'Whitespace CA',
    ];

    $replaceChain = invokeIntermediateChainGuard(mutationProbeOrder(), $data);

    expect($replaceChain)->toBeFalse()
        ->and($data)->toBe([
            'cert' => 'leaf',
            'issuer' => 'Whitespace CA',
        ]);
});

test('证书链门禁已有 issuer 且存量链未坏时移除入参、标记健康且不重复验签', function () {
    Log::spy();
    $chain = $this->makeRsaChain('existing-ok.example.com');
    Chain::create([
        'common_name' => $chain['issuer'],
        'intermediate_cert' => $chain['ca'],
    ]);
    $unverifiableIssuer = 'Existing Unverifiable CA '.bin2hex(random_bytes(4));
    Chain::create([
        'common_name' => $unverifiableIssuer,
        'intermediate_cert' => 'stored-ca',
    ]);

    $verifier = Mockery::mock(ChainVerifier::class);
    $verifier->shouldNotReceive('verifyIssued');
    app()->instance(ChainVerifier::class, $verifier);

    // 1) 真实合法存量链（inspectChain=ok）+ 不同入参：不覆写、移除 intermediate_cert、标记健康
    $okData = [
        'cert' => $chain['leaf'],
        'intermediate_cert' => 'different-incoming-ca',
        'issuer' => $chain['issuer'],
        'encryption_alg' => 'rsa',
    ];
    $okReplace = invokeIntermediateChainGuard(mutationProbeOrder(), $okData);

    expect($okReplace)->toBeFalse()
        ->and($okData)->toBe([
            'cert' => $chain['leaf'],
            'issuer' => $chain['issuer'],
            'encryption_alg' => 'rsa',
        ])
        ->and(ChainVerifier::isMarkedHealthy($chain['issuer'], trim($chain['ca'])))->toBeTrue();

    // 2) 非标准占位存量链（inspectChain=unverifiable）+ 不同入参：同样保留存量并移除 intermediate_cert
    $unverifiableData = [
        'cert' => 'leaf',
        'intermediate_cert' => 'incoming-ca',
        'issuer' => $unverifiableIssuer,
    ];
    $unverifiableReplace = invokeIntermediateChainGuard(mutationProbeOrder(), $unverifiableData);

    expect($unverifiableReplace)->toBeFalse()
        ->and($unverifiableData)->toBe([
            'cert' => 'leaf',
            'issuer' => $unverifiableIssuer,
        ])
        ->and(ChainVerifier::isMarkedHealthy($unverifiableIssuer, 'stored-ca'))->toBeTrue();

    Log::shouldNotHaveReceived('warning');
});

test('证书链门禁已有 issuer 且同值命中健康哈希时 O(1) 短路不复查也不自愈', function () {
    Log::spy();
    $g5 = $this->makeCrossSignedG5RsaChain('fastpath-healthy.example.cn');
    $disordered = implode("\n", [
        $g5['cross_signed_root_g5'],
        $g5['self_signed_root_g5'],
        $g5['ica'],
        $g5['global_root'],
    ]);
    Chain::create([
        'common_name' => $g5['issuer'],
        'intermediate_cert' => str_replace("\n", "\r\n", $disordered),
    ]);
    // 故意把乱序链标为已确证健康，用于证明命中同值快路径 1 时直接短路、不再走 inspectChain 与自愈
    ChainVerifier::markHealthy($g5['issuer'], trim($disordered));

    $verifier = Mockery::mock(ChainVerifier::class);
    $verifier->shouldNotReceive('verifyIssued');
    app()->instance(ChainVerifier::class, $verifier);

    $data = [
        'cert' => $g5['leaf'],
        'intermediate_cert' => str_replace("\n", "\r\n", $disordered),
        'issuer' => $g5['issuer'],
        'encryption_alg' => 'rsa',
    ];

    $replaceChain = invokeIntermediateChainGuard(mutationProbeOrder(), $data);

    expect($replaceChain)->toBeFalse()
        ->and($data)->toBe([
            'cert' => $g5['leaf'],
            'issuer' => $g5['issuer'],
            'encryption_alg' => 'rsa',
        ]);
    Log::shouldNotHaveReceived('warning');
});

test('证书链门禁已有 issuer 且存量链乱序未标记健康时同值入参也穿透规整自愈', function () {
    Log::spy();
    $g5 = $this->makeCrossSignedG5RsaChain('self-heal-same.example.cn');
    $disordered = implode("\n", [
        $g5['cross_signed_root_g5'],
        $g5['self_signed_root_g5'],
        $g5['ica'],
        $g5['global_root'],
    ]);
    $expected = $g5['ica']."\n".$g5['cross_signed_root_g5'];
    Chain::create([
        'common_name' => $g5['issuer'],
        'intermediate_cert' => $disordered,
    ]);

    $verifier = Mockery::mock(ChainVerifier::class);
    $verifier->shouldNotReceive('verifyIssued');
    app()->instance(ChainVerifier::class, $verifier);

    $data = [
        'cert' => $g5['leaf'],
        'intermediate_cert' => $disordered,
        'issuer' => $g5['issuer'],
        'encryption_alg' => 'rsa',
    ];

    $replaceChain = invokeIntermediateChainGuard(mutationProbeOrder(456), $data);

    expect($replaceChain)->toBeTrue()
        ->and($data)->toBe([
            'cert' => $g5['leaf'],
            'intermediate_cert' => $expected,
            'issuer' => $g5['issuer'],
            'encryption_alg' => 'rsa',
        ])
        ->and(ChainVerifier::isMarkedHealthy($g5['issuer'], $expected))->toBeTrue();
    Log::shouldHaveReceived('warning')->once()->with(
        '检测到存量中间证书失效或乱序，已替换为规范证书链',
        ['order_id' => 456, 'issuer' => $g5['issuer']]
    );
});

test('证书链门禁已有 issuer 且存量链失效但新链不合法时放弃替换并移除入参', function () {
    Log::spy();
    $sharedCn = 'Broken Stored CA '.bin2hex(random_bytes(4));
    $chain = $this->makeRsaChain('broken-stored.example.com', $sharedCn);
    [, , $wrongStoredCa] = $this->makeRsaCa($sharedCn);
    [, , $wrongIncomingCa] = $this->makeRsaCa($sharedCn);

    Chain::create([
        'common_name' => $sharedCn,
        'intermediate_cert' => $wrongStoredCa,
    ]);

    $verifier = Mockery::mock(ChainVerifier::class);
    $verifier->shouldNotReceive('verifyIssued');
    app()->instance(ChainVerifier::class, $verifier);

    $data = [
        'cert' => $chain['leaf'],
        'intermediate_cert' => $wrongIncomingCa,
        'issuer' => $sharedCn,
        'encryption_alg' => 'rsa',
    ];

    $replaceChain = invokeIntermediateChainGuard(mutationProbeOrder(457), $data);

    expect($replaceChain)->toBeFalse()
        ->and($data)->toBe([
            'cert' => $chain['leaf'],
            'issuer' => $sharedCn,
            'encryption_alg' => 'rsa',
        ])
        ->and(ChainVerifier::isMarkedHealthy($sharedCn, trim($wrongIncomingCa)))->toBeFalse();
    Log::shouldNotHaveReceived('warning');
});

test('证书链门禁 ok 保留原数据、标记健康且不告警', function () {
    $issuer = 'Probe OK CA '.bin2hex(random_bytes(4));
    $incoming = "ca\n";
    $verifier = Mockery::mock(ChainVerifier::class);
    $verifier->shouldReceive('verifyIssued')
        ->once()
        ->with('leaf', $incoming, 'rsa')
        ->andReturn('ok');
    $verifier->shouldReceive('lastOutput')->once()->andReturn('leaf.pem: OK');
    app()->instance(ChainVerifier::class, $verifier);
    $alert = Mockery::mock(SystemAlert::class);
    $alert->shouldNotReceive('send');
    app()->instance(SystemAlert::class, $alert);
    $data = [
        'cert' => 'leaf',
        'intermediate_cert' => $incoming,
        'issuer' => $issuer,
        'encryption_alg' => 'rsa',
    ];

    $replaceChain = invokeIntermediateChainGuard(mutationProbeOrder(), $data);

    expect($replaceChain)->toBeFalse()
        ->and($data)->toBe([
            'cert' => 'leaf',
            'intermediate_cert' => $incoming,
            'issuer' => $issuer,
            'encryption_alg' => 'rsa',
        ])
        ->and(ChainVerifier::isMarkedHealthy($issuer, 'ca'))->toBeTrue();
});

test('证书链门禁 verifyIssued 为 ok 但顺序检查为 bad 时降级拒写并告警', function (string $output, string $expectedDiagnostic) {
    Log::spy();
    $sharedCn = 'Order Invalid CA '.bin2hex(random_bytes(4));
    $chain = $this->makeRsaChain('order-invalid.example.com', $sharedCn);
    [, , $wrongCaPem] = $this->makeRsaCa($sharedCn);
    $wrongCaNormalized = str_replace("\r\n", "\n", $wrongCaPem);

    $verifier = Mockery::mock(ChainVerifier::class);
    $verifier->shouldReceive('verifyIssued')
        ->once()
        ->with($chain['leaf'], $wrongCaNormalized, 'rsa')
        ->andReturn('ok');
    $verifier->shouldReceive('lastOutput')->once()->andReturn($output);
    app()->instance(ChainVerifier::class, $verifier);

    $alert = Mockery::mock(SystemAlert::class);
    $alert->shouldReceive('send')->once()->with(
        'chain_verify',
        '证书链签名校验失败（坏链已拒写）',
        '订单 #789 上游返回的中间证书未签发叶证书，已拒绝保存该证书链，订单将转为待审核状态，等待重新同步。',
        ['order_id' => 789, 'issuer' => $sharedCn, 'reason' => 'chain_verify_failed'],
        'chain_bad:'.$sharedCn,
        24,
        'bad'
    )->andReturnTrue();
    app()->instance(SystemAlert::class, $alert);

    $data = [
        'cert' => $chain['leaf'],
        'intermediate_cert' => $wrongCaPem,
        'issuer' => $sharedCn,
        'encryption_alg' => 'rsa',
    ];

    $replaceChain = invokeIntermediateChainGuard(mutationProbeOrder(789), $data);

    expect($replaceChain)->toBeFalse()
        ->and($data)->toBe([
            'cert' => $chain['leaf'],
            'issuer' => $sharedCn,
            'encryption_alg' => 'rsa',
        ])
        ->and(ChainVerifier::isMarkedHealthy($sharedCn, trim($wrongCaNormalized)))->toBeFalse();
    Log::shouldHaveReceived('error')->once()->with(
        '证书链签名校验失败：中间证书未签发叶证书，拒写 chains',
        [
            'order_id' => 789,
            'issuer' => $sharedCn,
            'openssl_output' => $expectedDiagnostic,
        ]
    );
})->with([
    '保留验签器已有诊断' => ['leaf.pem: OK', 'leaf.pem: OK (chain order invalid)'],
    '没有验签器诊断时说明拒写原因' => ['', 'chain order invalid'],
]);

test('存量 SM2 链乱序时只接受经外部验签确认的替换链', function (string $verdict) {
    Log::spy();
    $chain = $this->makeSm2Chain('replace-sm2.example.com');
    [, , $wrongFirstCert] = $this->makeRsaCa('Unrelated Stored CA');
    $stored = $wrongFirstCert.$chain['ca'];
    $row = Chain::create(['common_name' => $chain['issuer'], 'intermediate_cert' => $stored]);
    $verifier = Mockery::mock(ChainVerifier::class);
    $verifier->shouldReceive('verifyIssued')->once()
        ->with($chain['leaf'], $chain['ca'], 'SM2')->andReturn($verdict);
    app()->instance(ChainVerifier::class, $verifier);

    $data = [
        'cert' => $chain['leaf'],
        'issuer' => $chain['issuer'],
        'intermediate_cert' => $chain['ca'],
        'encryption_alg' => 'SM2',
    ];
    $replace = invokeIntermediateChainGuard(mutationProbeOrder(), $data);

    if ($verdict === 'ok') {
        expect($replace)->toBeTrue()
            ->and($data['intermediate_cert'])->toBe($chain['ca'])
            ->and(ChainVerifier::isMarkedHealthy($chain['issuer'], trim($chain['ca'])))->toBeTrue();
        Log::shouldHaveReceived('warning')->once();
    } else {
        expect($replace)->toBeFalse()
            ->and($data)->not->toHaveKey('intermediate_cert')
            ->and(ChainVerifier::isMarkedHealthy($chain['issuer'], trim($chain['ca'])))->toBeFalse();
        Log::shouldNotHaveReceived('warning');
    }
    expect($row->fresh()->intermediate_cert)->toBe($stored);
})->with(['ok', 'bad', 'unverifiable']);

test('证书链门禁 bad 删除中间证书并精确记录日志和告警', function () {
    Log::spy();
    $issuer = 'Bad CA '.bin2hex(random_bytes(4));
    $verifier = Mockery::mock(ChainVerifier::class);
    $verifier->shouldReceive('verifyIssued')
        ->once()
        ->with('leaf', 'ca', '')
        ->andReturn('bad');
    $verifier->shouldReceive('lastOutput')->once()->andReturn('bad output');
    app()->instance(ChainVerifier::class, $verifier);
    $alert = Mockery::mock(SystemAlert::class);
    $alert->shouldReceive('send')->once()->with(
        'chain_verify',
        '证书链签名校验失败（坏链已拒写）',
        '订单 #321 上游返回的中间证书未签发叶证书，已拒绝保存该证书链，订单将转为待审核状态，等待重新同步。',
        ['order_id' => 321, 'issuer' => $issuer, 'reason' => 'chain_verify_failed'],
        'chain_bad:'.$issuer,
        24,
        'bad'
    )->andReturnTrue();
    app()->instance(SystemAlert::class, $alert);
    $data = [
        'cert' => 'leaf',
        'intermediate_cert' => 'ca',
        'issuer' => $issuer,
    ];

    $replaceChain = invokeIntermediateChainGuard(mutationProbeOrder(321), $data);

    expect($replaceChain)->toBeFalse()
        ->and($data)->toBe(['cert' => 'leaf', 'issuer' => $issuer])
        ->and(ChainVerifier::isMarkedHealthy($issuer, 'ca'))->toBeFalse();
    Log::shouldHaveReceived('error')->once()->with(
        '证书链签名校验失败：中间证书未签发叶证书，拒写 chains',
        ['order_id' => 321, 'issuer' => $issuer, 'openssl_output' => 'bad output']
    );
});

test('证书链门禁 unverifiable 放行数据并精确记录日志和告警', function () {
    Log::spy();
    $issuer = 'Unknown CA '.bin2hex(random_bytes(4));
    $verifier = Mockery::mock(ChainVerifier::class);
    $verifier->shouldReceive('verifyIssued')
        ->once()
        ->with('leaf', 'ca', 'sm2')
        ->andReturn('unverifiable');
    $verifier->shouldReceive('lastOutput')->once()->andReturn('missing openssl');
    app()->instance(ChainVerifier::class, $verifier);
    $alert = Mockery::mock(SystemAlert::class);
    $alert->shouldReceive('send')->once()->with(
        'chain_verify',
        '证书链签名校验无法执行（已放行写链）',
        '订单 #654 的证书链签名校验无法执行（证书校验工具不可用或输出异常），已放行保存证书链。'
            .'故障期间新写入的证书链建议人工复核（管理员控制台的证书链管理）。',
        ['order_id' => 654, 'issuer' => $issuer, 'reason' => 'openssl_unavailable'],
        'chain_unverifiable',
        24,
        'unavailable'
    )->andReturnTrue();
    app()->instance(SystemAlert::class, $alert);
    $data = [
        'cert' => 'leaf',
        'intermediate_cert' => 'ca',
        'issuer' => $issuer,
        'encryption_alg' => 'sm2',
    ];

    $replaceChain = invokeIntermediateChainGuard(mutationProbeOrder(654), $data);

    expect($replaceChain)->toBeFalse()
        ->and($data)->toBe([
            'cert' => 'leaf',
            'intermediate_cert' => 'ca',
            'issuer' => $issuer,
            'encryption_alg' => 'sm2',
        ])
        ->and(ChainVerifier::isMarkedHealthy($issuer, 'ca'))->toBeFalse();
    Log::shouldHaveReceived('error')->once()->with(
        '证书链签名校验无法执行（openssl 不可用或输出不可解析），已 fail-open 放行写链',
        [
            'order_id' => 654,
            'issuer' => $issuer,
            'openssl_output' => 'missing openssl',
        ]
    );
});
