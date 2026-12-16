<?php

use App\Models\Admin;
use App\Models\Cert;
use App\Models\Chain;
use App\Models\Order;
use App\Models\Setting;
use App\Models\SettingGroup;
use App\Services\Notification\NotificationCenter;
use App\Services\Order\Action;
use App\Services\Order\Api\Api;
use App\Services\Order\Utils\ChainVerifier;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Traits\CreatesTestData;
use Tests\Traits\GeneratesCertChains;

uses(CreatesTestData::class, GeneratesCertChains::class);

test('sync 将上游 Certum 审核 documents 原样持久化到证书', function () {
    Cache::flush();
    $documents = [
        ['type' => 'organization', 'status' => 'required', 'name' => '营业执照'],
        ['type' => 'authorization', 'status' => 'accepted', 'name' => '授权书'],
    ];

    $mock = Mockery::mock(Api::class);
    $mock->shouldReceive('get')->once()->andReturn([
        'code' => 1,
        'data' => [
            'status' => 'processing',
            'documents' => $documents,
        ],
    ]);
    app()->instance(Api::class, $mock);

    $order = $this->createTestOrder(
        $this->createTestUser(['balance' => '100.00']),
        $this->createTestProduct(['source' => 'default']),
        ['amount' => '100.00']
    );
    $cert = $this->createTestCert($order, ['status' => 'processing', 'action' => 'new', 'api_id' => 'certum-docs-001']);

    app(Action::class)->sync($order->id, true);

    expect($cert->refresh()->documents)->toBe($documents);
});

/**
 * F2-4 sync 证书链签名校验门禁行为（锁外 gate）。
 */

/** 绑定捕获 system_alert intent 的假 NotificationCenter，返回记录 system_alert 次数的状态对象 */
function bindChainAlertCenter(): object
{
    $state = new class
    {
        public int $systemAlertCount = 0;

        public ?string $lastReason = null;

        public ?array $lastContext = null;
    };

    $mock = Mockery::mock(NotificationCenter::class);
    $mock->shouldReceive('dispatch')->andReturnUsing(function ($intent) use ($state) {
        if ($intent->code === 'system_alert') {
            $state->systemAlertCount++;
            $state->lastReason = $intent->context['details']['reason'] ?? null;
            $state->lastContext = $intent->context;
        }
    });
    app()->instance(NotificationCenter::class, $mock);

    return $state;
}

/** 配置 admin 邮箱，令 SystemAlert 可解析到 admin 而真正派发 */
function setupChainAlertAdmin(): void
{
    Admin::factory()->create(['email' => 'ops@corp.example']);
    $group = SettingGroup::firstOrCreate(['name' => 'site'], ['title' => '站点', 'weight' => 1]);
    Setting::updateOrCreate(
        ['group_id' => $group->id, 'key' => 'adminEmail'],
        ['type' => 'string', 'value' => 'ops@corp.example', 'weight' => 0]
    );
    Setting::clearGroupCache($group->id);
}

// 9. sync 收坏链 → 拒写 + raw DB active + 模型 approving + 告警一次（dedup 二次不发）
test('sync 收坏链 → chains 无该 issuer、raw active、模型 approving、告警仅一次', function () {
    Cache::flush();
    setupChainAlertAdmin();
    $state = bindChainAlertCenter();
    Log::spy();

    // 坏链：leaf 由 CA-A 签发，intermediate 为同 CN 不同密钥的 CA-B（签名必不过）
    $sharedCn = 'Shared Bad CA '.bin2hex(random_bytes(4));
    $chain = $this->makeRsaChain('bad.example.com', $sharedCn);
    [, , $wrongCaPem] = $this->makeRsaCa($sharedCn);

    $upstream = [
        'code' => 1,
        'data' => [
            'cert' => $chain['leaf'],
            'intermediate_cert' => $wrongCaPem,
            'status' => 'active',
        ],
    ];

    $mock = Mockery::mock(Api::class);
    $mock->shouldReceive('get')->andReturn($upstream);
    app()->instance(Api::class, $mock);

    $makeCert = fn (string $apiId) => $this->createTestCert(
        $this->createTestOrder(
            $this->createTestUser(['balance' => '100.00']),
            $this->createTestProduct(['source' => 'default']),
            ['amount' => '100.00']
        ),
        ['status' => 'processing', 'action' => 'new', 'api_id' => $apiId]
    );

    $certA = $makeCert('ca-bad-001');
    app(Action::class)->sync($certA->order_id, true);

    // 坏链拒写：chains 表无该 issuer
    expect(Chain::where('common_name', $sharedCn)->exists())->toBeFalse();

    // raw DB status=active（绕 retrieved 钩子）
    expect(DB::table('certs')->where('id', $certA->id)->value('status'))->toBe('active');

    // 模型再检索 → retrieved 缺链翻 approving（自愈闭环可达）
    app()->forgetInstance('cert.chainMap');
    expect(Cert::find($certA->id)->status)->toBe('approving');

    // 告警派发一次，reason=chain_verify_failed
    expect($state->systemAlertCount)->toBe(1)
        ->and($state->lastReason)->toBe('chain_verify_failed')
        ->and($state->lastContext)->toBe([
            'category' => 'chain_verify',
            'title' => '证书链签名校验失败（坏链已拒写）',
            'message' => "订单 #{$certA->order_id} 上游返回的中间证书未签发叶证书，已拒绝保存该证书链，订单将转为待审核状态，等待重新同步。",
            'details' => [
                'order_id' => $certA->order_id,
                'issuer' => $sharedCn,
                'reason' => 'chain_verify_failed',
            ],
            'admin_email' => 'ops@corp.example',
        ]);
    Log::shouldHaveReceived('error')->once()->with(
        '证书链签名校验失败：中间证书未签发叶证书，拒写 chains',
        Mockery::on(fn (array $context): bool => $context['order_id'] === $certA->order_id
            && $context['issuer'] === $sharedCn
            && is_string($context['openssl_output'])
            && $context['openssl_output'] !== '')
    );

    // 第二单同 issuer 坏链 → SystemAlert dedup（固定指纹）→ 不再发
    $certB = $makeCert('ca-bad-002');
    app(Action::class)->sync($certB->order_id, true);

    expect($state->systemAlertCount)->toBe(1);
});

// 10. sync 收对链 → chains 写入、无告警
test('sync 收对链 → chains 写入且无告警', function () {
    Cache::flush();
    setupChainAlertAdmin();
    $state = bindChainAlertCenter();

    $chain = $this->makeRsaChain('good.example.com');

    $mock = Mockery::mock(Api::class);
    $mock->shouldReceive('get')->andReturn([
        'code' => 1,
        'data' => [
            'cert' => $chain['leaf'],
            'intermediate_cert' => $chain['ca'],
            'status' => 'active',
        ],
    ]);
    app()->instance(Api::class, $mock);

    $order = $this->createTestOrder(
        $this->createTestUser(['balance' => '100.00']),
        $this->createTestProduct(['source' => 'default']),
        ['amount' => '100.00']
    );
    $cert = $this->createTestCert($order, ['status' => 'processing', 'action' => 'new', 'api_id' => 'ca-good-001']);
    app(Action::class)->sync($cert->order_id, true);

    // 对链写入 chains，值为上游 intermediate 原文
    expect(Chain::where('common_name', $chain['issuer'])->exists())->toBeTrue()
        ->and(Chain::where('common_name', $chain['issuer'])->value('intermediate_cert'))->toBe($chain['ca']);

    // active 且已有链 → 模型不降级
    app()->forgetInstance('cert.chainMap');
    expect(Cert::find($cert->id)->status)->toBe('active');

    // 无告警
    expect($state->systemAlertCount)->toBe(0);
});

// 11. unverifiable → 链照写（fail-open）+ 告警
test('sync openssl 不可用（unverifiable）→ 链照写 fail-open + 告警', function () {
    Cache::flush();
    setupChainAlertAdmin();
    $state = bindChainAlertCenter();
    Log::spy();

    $chain = $this->makeRsaChain('failopen.example.com');

    // ChainVerifier 强制返回 unverifiable（模拟 openssl 不可用/运行性失败）
    $verifier = Mockery::mock(ChainVerifier::class);
    $verifier->shouldReceive('verifyIssued')->andReturn('unverifiable');
    $verifier->shouldReceive('lastOutput')->andReturn('mock: openssl 不可用');
    app()->instance(ChainVerifier::class, $verifier);

    $mock = Mockery::mock(Api::class);
    $mock->shouldReceive('get')->andReturn([
        'code' => 1,
        'data' => [
            'cert' => $chain['leaf'],
            'intermediate_cert' => $chain['ca'],
            'status' => 'active',
        ],
    ]);
    app()->instance(Api::class, $mock);

    $order = $this->createTestOrder(
        $this->createTestUser(['balance' => '100.00']),
        $this->createTestProduct(['source' => 'default']),
        ['amount' => '100.00']
    );
    $cert = $this->createTestCert($order, ['status' => 'processing', 'action' => 'new', 'api_id' => 'ca-unverif-001']);
    app(Action::class)->sync($cert->order_id, true);

    // fail-open：链照写
    expect(Chain::where('common_name', $chain['issuer'])->exists())->toBeTrue();

    // 告警派发，reason=openssl_unavailable
    expect($state->systemAlertCount)->toBe(1)
        ->and($state->lastReason)->toBe('openssl_unavailable')
        ->and($state->lastContext)->toBe([
            'category' => 'chain_verify',
            'title' => '证书链签名校验无法执行（已放行写链）',
            'message' => "订单 #{$cert->order_id} 的证书链签名校验无法执行（证书校验工具不可用或输出异常），已放行保存证书链。"
                .'故障期间新写入的证书链建议人工复核（管理员控制台的证书链管理）。',
            'details' => [
                'order_id' => $cert->order_id,
                'issuer' => $chain['issuer'],
                'reason' => 'openssl_unavailable',
            ],
            'admin_email' => 'ops@corp.example',
        ]);
    Log::shouldHaveReceived('error')->once()->with(
        '证书链签名校验无法执行（openssl 不可用或输出不可解析），已 fail-open 放行写链',
        [
            'order_id' => $cert->order_id,
            'issuer' => $chain['issuer'],
            'openssl_output' => 'mock: openssl 不可用',
        ]
    );
});

test('证书链门禁任一必需字段为空时不调用验签器', function (array $data) {
    $verifier = Mockery::mock(ChainVerifier::class);
    $verifier->shouldNotReceive('verifyIssued');
    app()->instance(ChainVerifier::class, $verifier);

    $order = new Order(['id' => 123]);
    $method = new ReflectionMethod(Action::class, 'guardIntermediateChain');
    $method->invokeArgs(app(Action::class), [$order, &$data]);
})->with([
    '缺 leaf' => [['cert' => '', 'intermediate_cert' => 'ca', 'issuer' => 'issuer']],
    '缺 intermediate' => [['cert' => 'leaf', 'intermediate_cert' => '', 'issuer' => 'issuer']],
    '缺 issuer' => [['cert' => 'leaf', 'intermediate_cert' => 'ca', 'issuer' => '']],
]);

test('sync 首次收到乱序 4 证书包时自动规整为有序 2 证书链写入 chains', function () {
    Cache::flush();
    $g5 = $this->makeCrossSignedG5RsaChain('mail.bpu.example.cn');
    $disordered = implode("\n", [
        $g5['cross_signed_root_g5'],
        $g5['self_signed_root_g5'],
        $g5['ica'],
        $g5['global_root'],
    ]);
    $expected = $g5['ica']."\n".$g5['cross_signed_root_g5'];

    $mock = Mockery::mock(Api::class);
    $mock->shouldReceive('get')->once()->andReturn([
        'code' => 1,
        'data' => [
            'cert' => $g5['leaf'],
            'intermediate_cert' => $disordered,
            'status' => 'active',
        ],
    ]);
    app()->instance(Api::class, $mock);

    $order = $this->createTestOrder(
        $this->createTestUser(['balance' => '100.00']),
        $this->createTestProduct(['source' => 'default']),
        ['amount' => '100.00']
    );
    $cert = $this->createTestCert($order, ['status' => 'processing', 'action' => 'new', 'api_id' => 'ca-g5-norm-001']);

    $chainUpdates = 0;
    DB::listen(function ($query) use (&$chainUpdates) {
        if (str_starts_with($query->sql, 'update `chains`')) {
            $chainUpdates++;
        }
    });
    app(Action::class)->sync($order->id, true);

    expect(Chain::where('common_name', $g5['issuer'])->value('intermediate_cert'))->toBe($expected)
        ->and($chainUpdates)->toBe(0);
});

test('sync 稳态命中合法存量链时零 exec 零写链，不同打包也不覆盖存量', function () {
    Cache::flush();
    $g5 = $this->makeCrossSignedG5RsaChain('steady.example.cn');
    $cleanChain = $g5['ica']."\n".$g5['cross_signed_root_g5'];
    Chain::create([
        'common_name' => $g5['issuer'],
        'intermediate_cert' => $cleanChain,
    ]);

    // 确认整个 sync 不触发 OpenSSL CLI exec（verifyIssued 绝不被调用）
    $verifier = Mockery::mock(ChainVerifier::class);
    $verifier->shouldNotReceive('verifyIssued');
    app()->instance(ChainVerifier::class, $verifier);

    $mock = Mockery::mock(Api::class);
    $mock->shouldReceive('get')->twice()->andReturn(
        [
            'code' => 1,
            'data' => [
                'cert' => $g5['leaf'],
                'intermediate_cert' => $cleanChain,
                'status' => 'active',
            ],
        ],
        [
            'code' => 1,
            'data' => [
                'cert' => $g5['leaf'],
                'intermediate_cert' => $g5['ica'], // 不同打包但存量已合法
                'status' => 'active',
            ],
        ],
    );
    app()->instance(Api::class, $mock);

    $order = $this->createTestOrder(
        $this->createTestUser(['balance' => '100.00']),
        $this->createTestProduct(['source' => 'default']),
        ['amount' => '100.00']
    );
    $this->createTestCert($order, ['status' => 'active', 'action' => 'new', 'api_id' => 'ca-g5-steady-001']);

    $chainWrites = 0;
    DB::listen(function ($q) use (&$chainWrites) {
        if (str_contains($q->sql, 'chains') && (str_starts_with(strtolower(ltrim($q->sql)), 'insert') || str_starts_with(strtolower(ltrim($q->sql)), 'update'))) {
            $chainWrites++;
        }
    });

    app(Action::class)->sync($order->id, true);
    Cache::store('runtime')->flush();
    app(Action::class)->sync($order->id, true);

    expect($chainWrites)->toBe(0)
        ->and(Chain::where('common_name', $g5['issuer'])->value('intermediate_cert'))->toBe($cleanChain);
});

test('sync 发现历史乱序坏链（pzo.chains#53 场景）时一次性自愈替换，后续同步零写入', function () {
    Cache::flush();
    $g5 = $this->makeCrossSignedG5RsaChain('heal.example.cn');
    $disordered = implode("\n", [
        $g5['cross_signed_root_g5'],
        $g5['self_signed_root_g5'],
        $g5['ica'],
        $g5['global_root'],
    ]);
    $cleanChain = $g5['ica']."\n".$g5['cross_signed_root_g5'];

    Chain::create([
        'common_name' => $g5['issuer'],
        'intermediate_cert' => $disordered,
    ]);

    $mock = Mockery::mock(Api::class);
    $mock->shouldReceive('get')->twice()->andReturn([
        'code' => 1,
        'data' => [
            'cert' => $g5['leaf'],
            'intermediate_cert' => $disordered, // 即使未升级上游仍返回同款乱序 4 证书包，也能免删链直接规整自愈
            'status' => 'active',
        ],
    ]);
    app()->instance(Api::class, $mock);

    $order = $this->createTestOrder(
        $this->createTestUser(['balance' => '100.00']),
        $this->createTestProduct(['source' => 'default']),
        ['amount' => '100.00']
    );
    $cert = $this->createTestCert($order, [
        'status' => 'active',
        'action' => 'new',
        'api_id' => 'ca-g5-heal-001',
        'issuer' => $g5['issuer'],
    ]);
    expect($cert->fresh()->intermediate_cert)->toBe($disordered);
    $chainSeenByObserver = null;
    Cert::saved(function (Cert $saved) use ($cert, &$chainSeenByObserver) {
        if ($saved->id === $cert->id) {
            $chainSeenByObserver = $saved->intermediate_cert;
        }
    });

    $chainUpdates = 0;
    $issuerReads = 0;
    DB::listen(function ($q) use (&$chainUpdates, &$issuerReads) {
        if (str_contains($q->sql, 'chains') && str_starts_with(strtolower(ltrim($q->sql)), 'update')) {
            $chainUpdates++;
        }
        if (str_starts_with($q->sql, 'select') && str_contains($q->sql, 'from `chains` where `common_name`')) {
            $issuerReads++;
        }
    });

    // 第一次 sync：检测到存量链乱序，自愈更新一次并清 chainMap 缓存
    app(Action::class)->sync($order->id, true);
    expect($chainUpdates)->toBe(1)
        ->and($issuerReads)->toBe(1)
        ->and($chainSeenByObserver)->toBe($cleanChain)
        ->and(Chain::where('common_name', $g5['issuer'])->value('intermediate_cert'))->toBe($cleanChain)
        ->and(Cert::find($cert->id)->intermediate_cert)->toBe($cleanChain);

    // 第二次 sync：命中稳态快路径，不再更新 chains
    Cache::store('runtime')->flush();
    app(Action::class)->sync($order->id, true);
    expect($chainUpdates)->toBe(1);
});

test('sync 在门禁后存量链被删除时用已验签的链补建', function () {
    $chain = $this->makeRsaChain('removed-chain.example.com');
    [, , $wrongCa] = $this->makeRsaCa($chain['issuer']);
    $row = Chain::create(['common_name' => $chain['issuer'], 'intermediate_cert' => $wrongCa]);
    $order = $this->createTestOrder(
        $this->createTestUser(),
        $this->createTestProduct(['source' => 'default']),
    );
    $cert = $this->createTestCert($order, ['status' => 'processing', 'api_id' => '82']);

    $api = Mockery::mock(Api::class);
    $api->shouldReceive('get')->once()->with($order->id)->andReturn([
        'code' => 1,
        'data' => ['cert' => $chain['leaf'], 'intermediate_cert' => $chain['ca'], 'status' => 'active'],
    ]);
    $this->instance(Api::class, $api);

    // 门禁读到旧链后、同步开始写回前，模拟共享链已被另一操作删除。
    DB::listen(function ($query) use ($row) {
        if (str_starts_with($query->sql, 'select `intermediate_cert` from `chains` where')) {
            $row->delete();
        }
    });

    app(Action::class)->sync($order->id, true, true);

    $replacement = Chain::where('common_name', $chain['issuer'])->sole();
    expect($replacement->id)->not->toBe($row->id)
        ->and($replacement->intermediate_cert)->toBe($chain['ca'])
        ->and($cert->fresh()->status)->toBe('active');
});
