<?php

use App\Services\Delegation\AutoDcvTxtService;
use App\Services\Delegation\DelegationDnsService;
use App\Services\Order\Action;
use App\Services\Order\Api\Api;
use Tests\Traits\CreatesTestData;

uses(CreatesTestData::class);

/**
 * F2-2 上游 DCV token 轮换时 mergeValidation 保留旧 auto_txt_written 缺陷修复。
 *
 * 前提：本条正确性依赖「上游 get/commit 对同一 DCV token 返回稳定 value，仅真轮换才变」。
 * value 未变严格 no-op（护栏，防上游 value 不稳定时每轮 append 风暴）。
 */

/** 反射调用受保护的 mergeValidation */
function callMergeValidation(array $api, array $cert, bool $singleDomain = false, string $ca = ''): array
{
    $action = app(Action::class);
    $ref = new ReflectionMethod($action, 'mergeValidation');
    $ref->setAccessible(true);

    return $ref->invoke($action, $api, $cert, null, null, $singleDomain, $ca);
}

// 1. value 轮换 → 剔除 auto_txt_written 标记、保留 delegation_*、取新 value
test('token 轮换（value 不等）→ 剔除 auto_txt_written、保留 delegation_*', function () {
    $api = [
        ['domain' => 'example.com', 'method' => 'txt', 'host' => '_dnsauth.example.com', 'value' => 'NEW-TOKEN'],
    ];
    $cert = [
        [
            'domain' => 'example.com', 'method' => 'txt', 'host' => '_dnsauth.example.com', 'value' => 'OLD-TOKEN',
            'auto_txt_written' => true, 'auto_txt_written_at' => '2020-01-01 00:00:00',
            'delegation_id' => 42, 'delegation_valid' => true, 'delegation_zone' => 'example.com',
        ],
    ];

    $merged = callMergeValidation($api, $cert);

    expect($merged[0]['value'])->toBe('NEW-TOKEN')
        ->and($merged[0])->not->toHaveKey('auto_txt_written')
        ->and($merged[0])->not->toHaveKey('auto_txt_written_at')
        // 委托信息保留（委托未变，仅 token 变）
        ->and($merged[0]['delegation_id'])->toBe(42)
        ->and($merged[0]['delegation_valid'])->toBeTrue();
});

test('上游不能覆盖本地委托字段', function () {
    $api = [[
        'domain' => 'example.com',
        'method' => 'txt',
        'value' => 'SAME-TOKEN',
        'delegation_id' => 999,
        'delegation_target' => 'attacker.other.example',
        'delegation_zone' => 'other.example',
        'delegation_valid' => false,
        'auto_txt_written' => false,
        'auto_txt_written_at' => '2099-01-01 00:00:00',
    ]];
    $cert = [[
        'domain' => 'example.com',
        'method' => 'txt',
        'value' => 'SAME-TOKEN',
        'delegation_id' => 42,
        'delegation_target' => 'label.proxy.example',
        'delegation_zone' => 'example.com',
        'delegation_valid' => true,
        'auto_txt_written' => true,
        'auto_txt_written_at' => '2020-01-01 00:00:00',
    ]];

    $merged = callMergeValidation($api, $cert);

    expect($merged[0]['delegation_id'])->toBe(42)
        ->and($merged[0]['delegation_target'])->toBe('label.proxy.example')
        ->and($merged[0]['delegation_zone'])->toBe('example.com')
        ->and($merged[0]['delegation_valid'])->toBeTrue()
        ->and($merged[0]['auto_txt_written'])->toBeTrue()
        ->and($merged[0]['auto_txt_written_at'])->toBe('2020-01-01 00:00:00');
});

test('本地无委托信息时忽略上游注入的委托字段', function () {
    $api = [[
        'domain' => 'example.com',
        'method' => 'txt',
        'value' => 'TOKEN',
        'delegation_id' => 999,
        'delegation_target' => 'attacker.other.example',
        'delegation_zone' => 'other.example',
        'delegation_valid' => true,
        'auto_txt_written' => true,
        'auto_txt_written_at' => '2099-01-01 00:00:00',
    ]];

    $merged = callMergeValidation($api, []);

    expect($merged[0])->not->toHaveKeys([
        'delegation_id',
        'delegation_target',
        'delegation_zone',
        'delegation_valid',
        'auto_txt_written',
        'auto_txt_written_at',
    ]);
});

// 2. 护栏：value 相同 → 标记保留、无剔除
test('value 相同 → 保留 auto_txt_written 标记（no-op 护栏，防 append 风暴）', function () {
    $api = [
        ['domain' => 'example.com', 'method' => 'txt', 'host' => '_dnsauth.example.com', 'value' => 'SAME-TOKEN'],
    ];
    $cert = [
        [
            'domain' => 'example.com', 'method' => 'txt', 'host' => '_dnsauth.example.com', 'value' => 'SAME-TOKEN',
            'auto_txt_written' => true, 'auto_txt_written_at' => '2020-01-01 00:00:00',
            'delegation_id' => 42, 'delegation_valid' => true,
        ],
    ];

    $merged = callMergeValidation($api, $cert);

    expect($merged[0]['auto_txt_written'])->toBeTrue()
        ->and($merged[0]['auto_txt_written_at'])->toBe('2020-01-01 00:00:00');
});

// 2b. file 方法项无 value 键 → 判据取不到 → 不剔除（安全，file 不涉委托 txt 标记）
test('file 项无 value 键 → 不剔除（缺判据）', function () {
    $api = [
        ['domain' => 'example.com', 'method' => 'file', 'name' => 'x.txt', 'content' => 'c'],
    ];
    $cert = [
        [
            'domain' => 'example.com', 'method' => 'file',
            'auto_txt_written' => true, 'auto_txt_written_at' => '2020-01-01 00:00:00',
        ],
    ];

    $merged = callMergeValidation($api, $cert);

    expect($merged[0]['auto_txt_written'])->toBeTrue();
});

// 3. 端到端：merge 清标记后 writeDelegationTxtRecords 触发 setTxtByLabel 重写新 token
test('token 轮换后 writeDelegationTxtRecords 重写新 token（setTxtByLabel 被调用）', function () {
    $user = $this->createTestUser();
    $delegation = $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'valid' => true,
    ]);

    $api = [
        ['domain' => 'example.com', 'method' => 'txt', 'host' => '_dnsauth.example.com', 'value' => 'NEW-TOKEN'],
    ];
    $cert = [
        [
            'domain' => 'example.com', 'method' => 'txt', 'host' => '_dnsauth.example.com', 'value' => 'OLD-TOKEN',
            'auto_txt_written' => true, 'auto_txt_written_at' => '2020-01-01 00:00:00',
            'delegation_id' => $delegation->id, 'delegation_valid' => true,
        ],
    ];

    $merged = callMergeValidation($api, $cert);
    // 轮换后标记已清
    expect($merged[0])->not->toHaveKey('auto_txt_written');

    // stub DelegationDnsService：断言 setTxtByLabel 以新 token 被调用一次
    $dns = Mockery::mock(DelegationDnsService::class);
    $dns->shouldReceive('setTxtByLabel')
        ->once()
        ->with($delegation->proxy_domain, $delegation->label, ['NEW-TOKEN'])
        ->andReturnTrue();
    app()->instance(DelegationDnsService::class, $dns);

    $action = app(Action::class);
    $ref = new ReflectionMethod($action, 'writeDelegationTxtRecords');
    $ref->setAccessible(true);
    $result = $ref->invoke($action, $merged);

    // 写入后重新标记 auto_txt_written
    expect($result[0]['auto_txt_written'])->toBeTrue();

    Mockery::close();
});

test('同步 Certum 旧快照换 owner 或验证方法时移除原绑定，旧 TXT write 不会继续', function (string $method, string $host, ?string $value) {
    $user = $this->createTestUser();
    $product = $this->createTestProduct(['ca' => 'certum']);
    $order = $this->createTestOrder($user, $product);
    $delegation = $this->createTestDelegation($user, ['zone' => 'api.example.com', 'prefix' => '_certum']);
    $cert = $this->createTestCert($order, [
        'api_id' => 'certum-gateway-order',
        'action' => 'reissue',
        'status' => 'processing',
        'dcv' => ['method' => 'txt', 'ca' => 'certum', 'is_delegate' => true, 'dns' => ['host' => '_certum', 'value' => 'OldToken']],
        'validation' => [[
            'domain' => 'API.EXAMPLE.COM', 'method' => 'txt', 'host' => '_certum.api', 'value' => 'OldToken',
            'delegation_id' => $delegation->id, 'delegation_target' => $delegation->target_fqdn,
            'is_delegate' => true, 'auto_txt_written' => true, 'error' => ['manual' => '旧错误'],
        ]],
    ]);
    $row = ['domain' => 'api.example.com', 'method' => $method, 'host' => $host, 'error' => []];
    if ($value !== null) {
        $row['value'] = $value;
    }
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('get')->once()->with($order->id)->andReturn([
        'code' => 1,
        'data' => ['status' => 'processing', 'dcv' => ['method' => $method], 'validation' => [$row]],
    ]);
    app()->instance(Api::class, $api);

    app(Action::class)->sync($order->id, true);

    $cert->refresh();
    expect($cert->dcv)->not->toHaveKey('is_delegate')
        ->and($cert->validation[0])->toMatchArray(['host' => $method === 'cname' ? '_certum' : $host, 'method' => $method, 'error' => []])
        ->and($cert->validation[0])->not->toHaveKeys(['delegation_target', 'delegation_id', 'auto_txt_written'])
        ->and($cert->validation[0]['value'] ?? '')->toBe($value ?? '')
        ->and($order->fresh()->latest_cert_id)->toBe($cert->id)
        ->and((new AutoDcvTxtService)->shouldProcessDelegation($order->fresh()))->toBeFalse();
})->with([
    ['txt', '_certum.example.com', 'ParentToken'],
    ['txt', '_certum.example.com', null],
    ['cname', '_certum.api', 'target.certum.pl'],
]);

test('同一 owner 的完整和根域相对写法保留委托，匹配域名时忽略大小写', function () {
    $merged = callMergeValidation(
        [['domain' => 'api.example.com', 'method' => 'txt', 'host' => '_certum.api', 'value' => 'SameToken', 'error' => []]],
        [['domain' => 'API.EXAMPLE.COM.', 'method' => 'txt', 'host' => '_certum.api.example.com.', 'value' => 'SameToken', 'delegation_id' => 42, 'auto_txt_written' => true]],
    );

    expect($merged[0])->toMatchArray(['delegation_id' => 42, 'auto_txt_written' => true, 'error' => []]);
});

test('只有已签发 Certum 的显式空验证快照清除旧挑战和委托', function (string $ca, string $status, array $snapshot, bool $dcvCleared, bool $validationCleared) {
    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct(['ca' => $ca]));
    $oldDcv = ['method' => 'txt', 'ca' => $ca, 'is_delegate' => true, 'dns' => ['host' => '_certum', 'value' => 'OldToken']];
    $oldValidation = [[
        'domain' => 'example.com', 'method' => 'txt', 'host' => '_certum', 'value' => 'OldToken',
        'delegation_id' => 42, 'delegation_target' => 'old.proxy.test', 'auto_txt_written' => true,
    ]];
    $cert = $this->createTestCert($order, [
        'action' => 'reissue', 'api_id' => 'gateway-order', 'status' => $status,
        'dcv' => $oldDcv, 'validation' => $oldValidation,
    ]);
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('get')->once()->andReturn(['code' => 1, 'data' => $snapshot + ['status' => $status]]);
    app()->instance(Api::class, $api);

    app(Action::class)->sync($order->id, true);

    $cert->refresh();
    if ($validationCleared && ! $dcvCleared) {
        $oldDcv = $snapshot['dcv'];
        $oldDcv += ['is_delegate' => true, 'ca' => $ca];
    }
    expect($cert->dcv)->toEqual($dcvCleared ? ['method' => 'txt', 'is_delegate' => true, 'ca' => $ca] : $oldDcv)
        ->and($cert->validation)->toBe($validationCleared ? null : $oldValidation);
})->with([
    ['certum', 'active', ['dcv' => null, 'validation' => null], true, true],
    ['certum', 'active', ['dcv' => null], true, true],
    ['certum', 'active', ['validation' => null], true, true],
    ['certum', 'active', ['dcv' => ['method' => 'txt', 'dns' => ['value' => 'NewToken']], 'validation' => null], false, true],
    ['certum', 'active', [], false, false],
    ['certum', 'processing', ['dcv' => null, 'validation' => null], false, false],
    ['sectigo', 'active', ['dcv' => null, 'validation' => null], false, false],
]);

test('历史裸前缀与相同子域的相对主机名互换时保留委托绑定和写入标记', function (string $oldHost, string $newHost) {
    $merged = callMergeValidation(
        [['domain' => 'api.example.com', 'method' => 'txt', 'host' => $newHost, 'value' => 'Same']],
        [['domain' => 'api.example.com', 'method' => 'txt', 'host' => $oldHost, 'value' => 'Same',
            'delegation_id' => 42, 'delegation_target' => 'label.proxy.test', 'auto_txt_written' => true]],
    );

    expect($merged[0])->toMatchArray(['delegation_id' => 42, 'delegation_target' => 'label.proxy.test', 'auto_txt_written' => true]);
})->with([
    ['_pki-validation', '_pki-validation.api'],
    ['_pki-validation.api', '_pki-validation'],
]);

test('www 单域的不同主机写法按必查的根域解释', function (string $host) {
    $merged = callMergeValidation(
        [['domain' => 'www.example.com', 'method' => 'txt', 'host' => $host, 'value' => 'Same']],
        [['domain' => 'www.example.com', 'method' => 'txt', 'host' => '_dnsauth', 'value' => 'Same',
            'delegation_zone' => 'example.com', 'delegation_id' => 42, 'delegation_target' => 'label.proxy.test']],
        true, 'digicert',
    );

    expect($merged[0])->toMatchArray(['delegation_id' => 42, 'delegation_target' => 'label.proxy.test']);
})->with(['_dnsauth.example.com', '_dnsauth.www', '_dnsauth.www.example.com.']);

test('同步时按 SAN 补齐 Certum 单域名委托并优先使用逐域 TXT', function (string $names, ?string $templateValue, bool $withWww) {
    $this->configureTestDelegationProxyDomain();
    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct(['ca' => 'certum', 'total_max' => 1, 'gift_root_domain' => 0]));
    $root = $this->createTestDelegation($user, ['zone' => 'example.com', 'prefix' => '_certum']);
    $cert = $this->createTestCert($order, [
        'api_id' => 'certum-one-domain', 'status' => 'processing',
        'common_name' => 'example.com', 'alternative_names' => $names,
        'dcv' => ['method' => 'txt', 'ca' => 'certum', 'is_delegate' => true],
        'validation' => [[
            'domain' => 'example.com', 'method' => 'txt', 'host' => '_certum',
            'delegation_id' => $root->id, 'delegation_target' => $root->target_fqdn,
        ]],
    ]);
    $api = Mockery::mock(Api::class);
    $dcv = ['method' => 'txt'];
    if ($templateValue !== null) {
        $dcv['dns'] = ['host' => '_certum', 'value' => $templateValue];
    }
    $api->shouldReceive('get')->once()->andReturn(['code' => 1, 'data' => [
        'status' => 'processing', 'dcv' => $dcv,
        'validation' => [['domain' => 'example.com', 'method' => 'txt', 'host' => '_certum.example.com', 'value' => 'RootToken']],
    ]]);
    app()->instance(Api::class, $api);
    app(Action::class)->sync($order->id, true);

    $rows = collect($cert->fresh()->validation)->keyBy('domain');
    expect($rows)->toHaveCount($withWww ? 2 : 1)
        ->and($rows['example.com']['value'])->toBe('RootToken')
        ->and($rows['example.com']['delegation_id'])->toBe($root->id);
    if ($withWww) {
        expect($rows['www.example.com'])->toMatchArray([
            'delegation_target' => $root->target_fqdn, 'delegation_valid' => $rows['example.com']['delegation_valid'], 'value' => 'RootToken',
        ])->and($rows['www.example.com']['delegation_id'])->toBe($root->id);
    }
})->with([
    ['example.com', null, false],
    ['example.com,www.example.com', null, true],
    ['example.com,www.example.com', 'OrderToken', true],
]);

test('同步按冻结 CA 判断签发证据，单独的签发时间或 PEM 保留原挑战', function (bool $withTime, bool $withPem, bool $clearsChallenge) {
    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct(['ca' => 'sectigo']));
    $selection = ['method' => 'txt', 'is_delegate' => true, 'ca' => 'Certum'];
    $dcv = $selection + ['dns' => ['host' => '_certum', 'value' => 'OldToken']];
    $validation = [['domain' => 'example.com', 'method' => 'txt', 'value' => 'OldToken']];
    $cert = $this->createTestCert($order, [
        'api_id' => 'historic-certum', 'status' => 'approving', 'dcv' => $dcv, 'validation' => $validation,
    ]);
    $snapshot = ['dcv' => null, 'validation' => null];
    if ($withTime) {
        $snapshot['issued_at'] = now()->subDay()->timestamp;
    }
    if ($withPem) {
        $snapshot['cert'] = file_get_contents(base_path('tests/Fixtures/expired_rsa_leaf.pem'));
    }
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('get')->once()->with($order->id)->andReturn(['code' => 1, 'data' => $snapshot]);
    app()->instance(Api::class, $api);

    app(Action::class)->sync($order->id, true);

    $cert->refresh();
    expect($cert->dcv)->toEqual($clearsChallenge ? $selection : $dcv)
        ->and($cert->validation)->toBe($clearsChallenge ? null : $validation);
})->with([
    '签发时间和证书齐全' => [true, true, true],
    '仅收到签发时间' => [true, false, false],
    '仅收到证书正文' => [false, true, false],
]);

test('只同步订单模板与新 SAN 时保留原域独立挑战并为新增域生成委托', function () {
    $this->configureTestDelegationProxyDomain();
    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct(['ca' => 'certum', 'total_max' => 5]));
    $domain = 'api.example.com';
    $newDomain = 'www.example.com';
    $existing = $this->createTestDelegation($user, ['zone' => $domain, 'prefix' => '_certum']);
    $upstreamDcv = ['method' => 'txt', 'dns' => ['host' => '_certum', 'value' => 'OrderToken']];
    $cert = $this->createTestCert($order, [
        'api_id' => 'incremental-sans', 'status' => 'processing',
        'common_name' => $domain, 'alternative_names' => $domain,
        'dcv' => $upstreamDcv + ['is_delegate' => true, 'ca' => 'certum'],
        'validation' => [[
            'domain' => $domain, 'method' => 'txt', 'host' => '_certum.api', 'value' => 'DistinctApiToken',
            'delegation_id' => $existing->id, 'delegation_target' => $existing->target_fqdn,
        ]],
    ]);
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('get')->once()->with($order->id)->andReturn(['code' => 1, 'data' => [
        'dcv' => $upstreamDcv, 'alternative_names' => "$domain,$newDomain",
    ]]);
    app()->instance(Api::class, $api);

    app(Action::class)->sync($order->id, true);

    $cert->refresh();
    $rows = collect($cert->validation)->keyBy('domain');
    expect($cert->dcv)->toMatchArray(['is_delegate' => true, 'ca' => 'certum'])
        ->and($rows->keys()->all())->toBe([$domain, $newDomain])
        ->and($rows[$domain])->toMatchArray(['value' => 'DistinctApiToken', 'delegation_id' => $existing->id])
        ->and($rows[$newDomain])->toMatchArray(['value' => 'OrderToken', 'delegation_zone' => 'example.com'])
        ->and($rows[$newDomain]['delegation_id'])->not->toBe($existing->id);
});

test('同步到其他验证主机时按历史逐域绑定决定是否清除订单委托选择', function (array $previousBinding, bool $keepSelection) {
    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct(['ca' => 'certum', 'total_max' => 5]));
    $domain = 'api.example.com';
    $cert = $this->createTestCert($order, [
        'api_id' => 'legacy-selection', 'status' => 'processing',
        'common_name' => $domain, 'alternative_names' => $domain,
        'dcv' => ['method' => 'txt', 'is_delegate' => true, 'ca' => 'certum'],
        'validation' => [$previousBinding + ['domain' => $domain, 'method' => 'txt', 'host' => '_certum.api', 'value' => 'Original']],
    ]);
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('get')->once()->with($order->id)->andReturn(['code' => 1, 'data' => [
        'dcv' => ['method' => 'txt'],
        'validation' => [['domain' => $domain, 'method' => 'txt', 'host' => '_certum.example.com', 'value' => 'Updated']],
    ]]);
    app()->instance(Api::class, $api);

    app(Action::class)->sync($order->id, true);

    $cert->refresh();
    $expectedDcv = ['method' => 'txt'];
    if ($keepSelection) {
        $expectedDcv += ['is_delegate' => true, 'ca' => 'certum'];
    }
    expect($cert->dcv)->toEqual($expectedDcv)
        ->and($cert->validation[0])->toMatchArray(['value' => 'Updated', 'is_delegate' => false])
        ->and($cert->validation[0])->not->toHaveKey('delegation_id');
})->with([
    '历史记录只有绑定 ID' => [['delegation_id' => 42], false],
    '历史记录只有委托标记' => [['is_delegate' => true], false],
    '尚未建立逐域绑定' => [[], true],
]);
