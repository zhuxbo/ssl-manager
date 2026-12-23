<?php

use App\Exceptions\ApiResponseException;
use App\Models\CnameDelegation;
use App\Models\DeployToken;
use App\Models\DomainValidationRecord;
use App\Models\ErrorLog;
use App\Models\ProductPrice;
use App\Models\Setting;
use App\Services\Order\Action;
use App\Services\Order\Api\Api;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\Traits\ActsAsUser;
use Tests\Traits\CreatesTestData;

uses(ActsAsUser::class, CreatesTestData::class);

beforeEach(function () {
    $this->configureTestDelegationProxyDomain();
});

test('多域名同步按最新 SAN 绑定新挑战，保留已有冻结目标并隔离清单外域名', function () {
    $user = $this->createTestUser();
    // 产品现已换 CA，这张证书的验证仍冻结在 Certum。
    $order = $this->createTestOrder($user, $this->createTestProduct(['ca' => 'sectigo', 'total_max' => 4]));
    $existing = $this->createTestDelegation($user, ['zone' => 'api.example.com', 'prefix' => '_certum']);
    $historicTarget = $existing->label.'.previous-proxy.example.net';
    $cert = $this->createTestCert($order, [
        'status' => 'processing', 'api_id' => 'delegated-old-ca',
        'common_name' => 'api.example.com', 'alternative_names' => 'api.example.com',
        'dcv' => ['method' => 'txt', 'is_delegate' => true, 'ca' => 'certum'],
        'validation' => [[
            'domain' => 'API.EXAMPLE.COM.', 'method' => 'txt', 'host' => '_certum.api',
            'value' => 'StableToken', 'is_delegate' => true, 'delegation_id' => $existing->id,
            'delegation_zone' => $existing->zone, 'delegation_target' => $historicTarget,
            'auto_txt_written' => true,
        ]],
    ]);
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('get')->once()->with($order->id)->andReturn(['code' => 1, 'data' => [
        'status' => 'processing', 'alternative_names' => 'api.example.com,www.example.com',
        'dcv' => ['method' => 'TXT'],
        'validation' => [
            ['domain' => 'api.example.com', 'host' => '_CERTUM.API.EXAMPLE.COM.', 'value' => 'StableToken'],
            ['domain' => 'www.example.com', 'host' => '_certum.www.example.com', 'value' => 'NewToken'],
            ['domain' => 'outside.example.com', 'host' => '_certum.outside', 'value' => 'OtherToken',
                'delegation_id' => $existing->id, 'delegation_target' => $historicTarget, 'auto_txt_written' => true],
        ],
    ]]);
    app()->instance(Api::class, $api);

    app(Action::class)->sync($order->id, true);

    $cert->refresh();
    $rows = collect($cert->validation)->keyBy('domain');
    expect($cert->dcv)->toMatchArray(['method' => 'TXT', 'is_delegate' => true, 'ca' => 'certum'])
        ->and($rows['api.example.com'])->toMatchArray([
            'delegation_id' => $existing->id, 'delegation_zone' => 'api.example.com',
            'delegation_target' => $historicTarget, 'value' => 'StableToken', 'auto_txt_written' => true,
        ])
        ->and($rows['www.example.com'])->toMatchArray([
            'is_delegate' => true, 'delegation_zone' => 'example.com', 'host' => '_certum', 'value' => 'NewToken',
        ])
        ->and($rows['www.example.com']['delegation_id'])->not->toBe($existing->id)
        ->and($rows['outside.example.com']['is_delegate'])->toBeFalse()
        ->and($rows['outside.example.com'])->not->toHaveKeys(['delegation_id', 'delegation_target', 'auto_txt_written']);
    $this->assertDatabaseHas('cname_delegations', [
        'id' => $rows['www.example.com']['delegation_id'], 'user_id' => $user->id,
        'zone' => 'example.com', 'prefix' => '_certum',
    ]);
    $this->assertDatabaseMissing('cname_delegations', ['user_id' => $user->id, 'zone' => 'outside.example.com']);
});

test('Certum 单域名提交以根域 TXT 补齐委托，并保留裸域原目标', function (string $reported) {
    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct(['ca' => 'certum', 'total_max' => 1]));
    $root = $this->createTestDelegation($user, ['zone' => 'example.com', 'prefix' => '_certum']);
    $historicTarget = $root->label.'.original.example.net';
    $cert = $this->createTestCert($order, [
        'status' => 'pending', 'amount' => '100.00',
        'common_name' => 'example.com', 'alternative_names' => 'example.com,www.example.com',
        'dcv' => ['method' => 'txt', 'is_delegate' => true],
        'validation' => [[
            'domain' => 'example.com', 'method' => 'txt', 'delegation_id' => $root->id,
            'delegation_zone' => 'example.com', 'delegation_target' => $historicTarget,
        ]],
    ]);
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('new')->once()->andReturn(['code' => 1, 'data' => [
        'api_id' => 'certum-new', 'dcv' => ['method' => 'TXT'],
        'validation' => [['domain' => $reported, 'method' => 'TXT', 'host' => '_certum', 'value' => 'SharedToken']],
    ]]);
    app()->instance(Api::class, $api);

    try {
        app(Action::class)->commit($order->id);
        test()->fail('提交应返回订单结果');
    } catch (ApiResponseException $e) {
        expect($e->getApiResponse()['code'])->toBe(1);
    }

    $cert->refresh();
    $rows = collect($cert->validation)->keyBy('domain');
    expect($cert->status)->toBe('processing')
        ->and($rows)->toHaveCount(2)
        ->and($rows['www.example.com'])->toMatchArray([
            'delegation_zone' => 'example.com', 'host' => '_certum', 'value' => 'SharedToken', 'delegation_target' => $historicTarget,
        ])
        ->and($rows['www.example.com']['delegation_id'])->toBe($root->id)
        ->and($rows['example.com'])->toMatchArray([
            'delegation_id' => $root->id, 'delegation_target' => $historicTarget, 'delegation_zone' => $root->zone,
            'host' => '_certum', 'value' => 'SharedToken',
        ]);
})->with(['example.com', 'www.example.com']);

test('同步按 www 层级保留正确的委托域、冻结目标和写入状态', function (string $ca, string $prefix, string $domain, string $zone, string $expectedHost, int $count) {
    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct(['ca' => 'sectigo', 'total_max' => 1]));
    $delegation = $this->createTestDelegation($user, ['zone' => $zone, 'prefix' => $prefix]);
    $frozen = $delegation->label.'.old.example.net';
    $cert = $this->createTestCert($order, [
        'status' => 'processing', 'api_id' => 'old-single-domain', 'common_name' => $domain,
        'alternative_names' => $domain, 'dcv' => ['method' => 'txt', 'is_delegate' => true, 'ca' => $ca],
        'validation' => [[
            'domain' => strtoupper($domain), 'host' => $prefix.'.'.$domain, 'value' => 'SameToken',
            'delegation_id' => $delegation->id, 'delegation_zone' => $zone, 'delegation_target' => $frozen,
            'auto_txt_written' => true,
        ]],
    ]);
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('get')->once()->andReturn(['code' => 1, 'data' => [
        'status' => 'processing', 'dcv' => ['method' => 'txt'],
        'validation' => [['domain' => $domain, 'host' => $prefix.'.'.$zone.'.', 'value' => 'SameToken']],
    ]]);
    app()->instance(Api::class, $api);

    app(Action::class)->sync($order->id, true);

    $cert->refresh();
    expect($cert->validation)->toHaveCount($count)
        ->and($cert->validation[0])->toMatchArray([
            'delegation_id' => $delegation->id, 'delegation_zone' => $zone, 'delegation_target' => $frozen,
            'host' => $expectedHost, 'value' => 'SameToken', 'auto_txt_written' => true,
        ])
        ->and(CnameDelegation::where('user_id', $user->id)->count())->toBe($count);
})->with([
    ['digicert', '_dnsauth', 'www.example.com', 'example.com', '_dnsauth', 1],
    ['certum', '_certum', 'www.example.com', 'example.com', '_certum', 1],
    ['sectigo', '_pki-validation', 'www.a.api.example.co.uk', 'www.a.api.example.co.uk', '_pki-validation.www.a.api', 1],
]);

test('根域 TXT 轮换时同步缺省的 www 挑战并保留显式独立值', function (array $wwwUpstreamRow, string $expectedToken) {
    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct(['ca' => 'certum', 'total_max' => 1]));
    $root = $this->createTestDelegation($user, ['zone' => 'example.com', 'prefix' => '_certum']);
    $www = $this->createTestDelegation($user, ['zone' => 'www.example.com', 'prefix' => '_certum']);
    $cert = $this->createTestCert($order, [
        'status' => 'processing',
        'api_id' => 'certum-rot-1',
        'common_name' => 'example.com',
        'alternative_names' => 'example.com,www.example.com',
        'dcv' => ['method' => 'TXT', 'is_delegate' => true, 'ca' => 'certum'],
        'validation' => [
            [
                'domain' => 'example.com', 'method' => 'txt', 'host' => '_certum', 'value' => 'OldSharedToken',
                'is_delegate' => true, 'delegation_id' => $root->id, 'delegation_zone' => 'example.com',
                'delegation_target' => $root->target_fqdn, 'auto_txt_written' => true, 'auto_txt_written_at' => '2026-01-01 00:00:00',
            ],
            [
                'domain' => 'www.example.com', 'method' => 'txt', 'host' => '_certum.www', 'value' => 'OldSharedToken',
                'is_delegate' => true, 'delegation_id' => $www->id, 'delegation_zone' => 'www.example.com',
                'delegation_target' => $www->target_fqdn, 'auto_txt_written' => true, 'auto_txt_written_at' => '2026-01-01 00:00:00',
            ],
        ],
    ]);

    $api = Mockery::mock(Api::class);
    $api->shouldReceive('get')->once()->with($order->id)->andReturn([
        'code' => 1,
        'data' => [
            'status' => 'processing',
            'dcv' => ['method' => 'TXT'],
            'validation' => [
                ['domain' => 'example.com', 'method' => 'txt', 'host' => '_certum', 'value' => 'NewSharedToken'],
                $wwwUpstreamRow,
            ],
        ],
    ]);
    app()->instance(Api::class, $api);

    app(Action::class)->sync($order->id, true);

    $rows = collect($cert->fresh()->validation)->keyBy('domain');
    expect($rows['example.com']['value'])->toBe('NewSharedToken')
        ->and($rows['www.example.com']['value'])->toBe($expectedToken)
        ->and($rows['example.com'])->not->toHaveKey('auto_txt_written')
        ->and($rows['www.example.com'])->not->toHaveKey('auto_txt_written')
        ->and($rows['www.example.com']['host'])->toBe('_certum')
        ->and($rows['www.example.com']['delegation_id'])->toBe($root->id)
        ->and($rows['www.example.com']['delegation_target'])->toBe($root->target_fqdn);
})->with([
    'www 带根域 _certum 无 value' => [['domain' => 'www.example.com', 'method' => 'txt', 'host' => '_certum'], 'NewSharedToken'],
    'www 显式保留原值' => [['domain' => 'www.example.com', 'method' => 'txt', 'host' => '_certum', 'value' => 'OldSharedToken'], 'OldSharedToken'],
    'www 无 host 无 value（沿用本地 _certum.www）' => [['domain' => 'www.example.com', 'method' => 'txt'], 'NewSharedToken'],
]);

test('跨租户越权请求不会篡改他人验证退避记录或委托 TXT 已写标记', function () {
    Queue::fake();
    Cache::store('runtime')->flush();
    $victim = $this->createTestUser();
    $attacker = $this->createTestUser();
    $product = $this->createTestProduct(['ca' => 'sectigo', 'total_max' => 1, 'validation_methods' => ['txt', 'http', 'delegation']]);
    $order = $this->createTestOrder($victim, $product);
    $delegation = $this->createTestDelegation($victim, ['zone' => 'example.com', 'prefix' => '_pki-validation', 'valid' => true]);
    $cert = $this->createTestCert($order, [
        'status' => 'processing',
        'api_id' => 'sec-order-1',
        'common_name' => '*.example.com',
        'alternative_names' => '*.example.com',
        'dcv' => ['method' => 'txt', 'is_delegate' => true, 'ca' => 'sectigo'],
        'validation' => [[
            'domain' => '*.example.com', 'method' => 'txt', 'host' => '_pki-validation', 'value' => 'Tok',
            'is_delegate' => true, 'delegation_id' => $delegation->id, 'delegation_zone' => 'example.com',
            'delegation_target' => $delegation->target_fqdn, 'auto_txt_written' => true, 'auto_txt_written_at' => '2026-01-01 00:00:00',
        ]],
    ]);
    DomainValidationRecord::create([
        'order_id' => $order->id,
        'last_check_at' => now()->subHour(),
        'next_check_at' => now()->addHours(6),
    ]);

    $this->actingAsUser($attacker)->postJson("/api/order/revalidate/{$order->id}")
        ->assertOk()->assertJsonPath('code', 0)->assertJsonPath('msg', '订单或相关数据不存在');
    $this->actingAsUser($attacker)->postJson("/api/order/update-dcv/{$order->id}", ['method' => 'txt'])
        ->assertOk()->assertJsonPath('code', 0)->assertJsonPath('msg', '订单或相关数据不存在');
    $this->actingAsUser($attacker)->postJson('/api/order/batch-revalidate', ['ids' => [$order->id]])
        ->assertOk()->assertJsonPath('code', 0)->assertJsonPath('msg', '没有可以验证的订单');

    expect(DomainValidationRecord::where('order_id', $order->id)->exists())->toBeTrue()
        ->and($cert->fresh()->validation[0]['auto_txt_written'])->toBeTrue();
});

test('同租户请求被兼容性或 60 秒冷却守卫拦截时保留验证退避与已写标记', function () {
    Queue::fake();
    Cache::store('runtime')->flush();
    $victim = $this->createTestUser();
    $product = $this->createTestProduct(['ca' => 'sectigo', 'total_max' => 1, 'validation_methods' => ['txt', 'http', 'delegation']]);
    $order = $this->createTestOrder($victim, $product);
    $delegation = $this->createTestDelegation($victim, ['zone' => 'example.com', 'prefix' => '_pki-validation', 'valid' => true]);
    $cert = $this->createTestCert($order, [
        'status' => 'processing',
        'api_id' => 'sec-order-2',
        'common_name' => '*.example.com',
        'alternative_names' => '*.example.com',
        'dcv' => ['method' => 'txt', 'is_delegate' => true, 'ca' => 'sectigo'],
        'validation' => [[
            'domain' => '*.example.com', 'method' => 'txt', 'host' => '_pki-validation', 'value' => 'Tok',
            'is_delegate' => true, 'delegation_id' => $delegation->id, 'delegation_zone' => 'example.com',
            'delegation_target' => $delegation->target_fqdn, 'auto_txt_written' => true, 'auto_txt_written_at' => '2026-01-01 00:00:00',
        ]],
    ]);
    DomainValidationRecord::create([
        'order_id' => $order->id,
        'last_check_at' => now()->subHour(),
        'next_check_at' => now()->addHours(6),
    ]);

    $api = Mockery::mock(Api::class);
    $api->shouldReceive('revalidate')->once()->with($order->id)->andReturn(['code' => 1]);
    app()->instance(Api::class, $api);

    // 兼容性拒绝（通配符选 http）：不破坏退避与已写标记
    $this->actingAsUser($victim)->postJson("/api/order/update-dcv/{$order->id}", ['method' => 'http'])
        ->assertOk()->assertJsonPath('code', 0);
    expect(DomainValidationRecord::where('order_id', $order->id)->exists())->toBeTrue()
        ->and($cert->fresh()->validation[0]['auto_txt_written'])->toBeTrue();

    // 首次合法人工点击：清除标记并删除退避记录
    $this->actingAsUser($victim)->postJson("/api/order/revalidate/{$order->id}")
        ->assertOk()->assertJsonPath('code', 1);
    expect(DomainValidationRecord::where('order_id', $order->id)->exists())->toBeFalse()
        ->and($cert->fresh()->validation[0])->not->toHaveKey('auto_txt_written');

    // 重新写回标记与退避后，60s 冷却期内的重复点击被拦截，不得删除新写入的标记与退避
    $cert->update(['validation' => [array_merge($cert->fresh()->validation[0], ['auto_txt_written' => true])]]);
    DomainValidationRecord::create(['order_id' => $order->id, 'last_check_at' => now(), 'next_check_at' => now()->addMinute()]);

    $this->actingAsUser($victim)->postJson("/api/order/revalidate/{$order->id}")
        ->assertOk()->assertJsonPath('code', 0);
    expect(DomainValidationRecord::where('order_id', $order->id)->exists())->toBeTrue()
        ->and($cert->fresh()->validation[0]['auto_txt_written'])->toBeTrue();
});

test('Deploy 更新入口在默认委托代理域未配置时返回统一业务错误且不写异常日志', function () {
    ErrorLog::query()->delete();
    Setting::setValue('delegation', 'delegationDomain', '');

    $user = $this->createTestUser(['balance' => '500.00']);
    $token = DeployToken::factory()->create(['user_id' => $user->id]);
    $product = $this->createTestProduct([
        'ca' => 'sectigo',
        'total_max' => 1,
        'reissue' => 1,
        'renew' => 1,
        'validation_methods' => ['txt', 'delegation'],
    ]);
    ProductPrice::firstOrCreate(
        ['product_id' => $product->id, 'level_code' => $user->level_code, 'period' => 12],
        ['price' => '100.00', 'alternative_standard_price' => '0.00', 'alternative_wildcard_price' => '0.00'],
    );
    $order = $this->createTestOrder($user, $product, ['period_till' => now()->addDays(60)]);
    $this->createTestCert($order, [
        'status' => 'active',
        'common_name' => 'sub.example.com',
        'alternative_names' => 'sub.example.com',
        'issued_at' => now()->subDays(30),
        'expires_at' => now()->addDays(60),
    ]);

    $this->withHeaders(['Authorization' => "Bearer {$token->token}"])
        ->postJson('/api/deploy', [
            'order_id' => $order->id,
            'domains' => 'sub.example.com',
            'validation_method' => 'delegation',
        ])
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('msg', '默认委托代理域未配置或配置无效');

    expect(ErrorLog::count())->toBe(0);
});

test('同步唯一通配符别名时只绑定去星号后的委托域', function (string $zone, bool $existing) {
    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct(['ca' => 'digicert', 'total_max' => 5]));
    $san = '*.'.$zone;
    $binding = $this->createTestDelegation($user, ['zone' => $zone, 'prefix' => '_dnsauth']);
    $target = $binding->label.'.old.example.net';
    $cert = $this->createTestCert($order, [
        'status' => 'processing', 'api_id' => 'wildcard',
        'common_name' => $san, 'alternative_names' => $san,
        'dcv' => ['method' => 'txt', 'is_delegate' => true, 'ca' => 'digicert'],
        'validation' => $existing ? [[
            'domain' => $san, 'method' => 'txt', 'host' => '_dnsauth.'.$zone.'.',
            'delegation_id' => $binding->id, 'delegation_zone' => $zone, 'delegation_target' => $target,
            'value' => 'OldToken', 'auto_txt_written' => true,
        ]] : [],
    ]);
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('get')->once()->andReturn(['code' => 1, 'data' => [
        'status' => 'processing', 'dcv' => ['method' => 'txt'],
        'validation' => [['domain' => strtoupper($zone).'.', 'host' => '_dnsauth.'.$zone.'.', 'value' => 'NewToken']],
    ]]);
    app()->instance(Api::class, $api);

    $action = app(Action::class);
    $action->sync($order->id, true);
    $rows = $cert->refresh()->validation;
    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray([
            'domain' => $san, 'delegation_id' => $binding->id, 'delegation_zone' => $zone,
            'delegation_target' => $existing ? $target : $binding->target_fqdn, 'value' => 'NewToken',
        ])->not->toHaveKey('auto_txt_written')
        ->and($action->isValidationReady($rows, 'txt'))->toBeTrue()
        ->and(CnameDelegation::where('user_id', $user->id)->count())->toBe(1);
})->with([['api.example.com', false], ['www.example.com', true]]);
