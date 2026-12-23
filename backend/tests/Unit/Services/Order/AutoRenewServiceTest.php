<?php

use App\Models\CnameDelegation;
use App\Models\Setting;
use App\Services\Delegation\CnameDelegationService;
use App\Services\Delegation\DnsResolver;
use App\Services\Order\AutoRenewService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;
use Tests\Traits\CreatesTestData;

uses(TestCase::class, CreatesTestData::class, RefreshDatabase::class)->group('database');

beforeEach(function () {
    $this->seed = true;
    $this->seeder = DatabaseSeeder::class;
    $this->configureTestDelegationProxyDomain();
    $this->service = app(AutoRenewService::class);
});

afterEach(function () {
    Carbon::setTestNow();
    Mockery::close();
});

// ==================== willAutoRenewExecute ====================

test('will auto renew execute returns false when disabled', function () {
    $user = $this->createTestUser(['auto_settings' => ['auto_renew' => false, 'auto_reissue' => false]]);
    $product = $this->createTestProduct(['status' => 1, 'renew' => 1]);
    $order = $this->createTestOrder($user, $product, [
        'auto_renew' => false,
        'period_till' => now()->addDays(30),
    ]);
    $this->createTestCert($order, [
        'channel' => 'api',
        'expires_at' => now()->addDays(28),
    ]);

    $order->refresh();
    $result = $this->service->willAutoRenewExecute($order, $user);

    expect($result)->toBeFalse();
});

test('will auto renew execute order setting overrides user', function () {
    $user = $this->createTestUser(['auto_settings' => ['auto_renew' => true, 'auto_reissue' => false]]);
    $product = $this->createTestProduct(['status' => 1, 'renew' => 1]);
    $order = $this->createTestOrder($user, $product, [
        'auto_renew' => false, // 订单级别禁用
        'period_till' => now()->addDays(30),
    ]);
    $this->createTestCert($order, [
        'channel' => 'api',
        'expires_at' => now()->addDays(28),
    ]);

    $order->refresh();
    $result = $this->service->willAutoRenewExecute($order, $user);

    expect($result)->toBeFalse();
});

test('will auto renew execute falls back to user setting', function () {
    $user = $this->createTestUser(['auto_settings' => ['auto_renew' => true, 'auto_reissue' => false]]);
    $product = $this->createTestProduct(['status' => 1, 'renew' => 1]);
    $order = $this->createTestOrder($user, $product, [
        'auto_renew' => null, // 回落到用户设置
        'period_till' => now()->addDays(10), // ≤15天，走续费
    ]);
    $this->createTestCert($order, [
        'channel' => 'api',
        'expires_at' => now()->addDays(5),
    ]);

    $order->refresh();
    $result = $this->service->willAutoRenewExecute($order, $user);

    expect($result)->toBeTrue();
});

test('will auto renew execute returns false when product disabled', function () {
    $user = $this->createTestUser(['auto_settings' => ['auto_renew' => true, 'auto_reissue' => false]]);
    $product = $this->createTestProduct(['status' => 0, 'renew' => 1]); // 产品禁用
    $order = $this->createTestOrder($user, $product, [
        'auto_renew' => true,
        'period_till' => now()->addDays(10),
    ]);
    $this->createTestCert($order, [
        'channel' => 'api',
        'expires_at' => now()->addDays(28),
    ]);

    $order->refresh();
    $result = $this->service->willAutoRenewExecute($order, $user);

    expect($result)->toBeFalse();
});

test('will auto renew execute returns false when product not renewable', function () {
    $user = $this->createTestUser(['auto_settings' => ['auto_renew' => true, 'auto_reissue' => false]]);
    $product = $this->createTestProduct(['status' => 1, 'renew' => 0]); // 不支持续费
    $order = $this->createTestOrder($user, $product, [
        'auto_renew' => true,
        'period_till' => now()->addDays(10),
    ]);
    $this->createTestCert($order, [
        'channel' => 'api',
        'expires_at' => now()->addDays(28),
    ]);

    $order->refresh();
    $result = $this->service->willAutoRenewExecute($order, $user);

    expect($result)->toBeFalse();
});

test('will auto renew execute returns false when order has too many days remaining', function () {
    $user = $this->createTestUser(['auto_settings' => ['auto_renew' => true, 'auto_reissue' => false]]);
    $product = $this->createTestProduct(['status' => 1, 'renew' => 1]);
    $order = $this->createTestOrder($user, $product, [
        'auto_renew' => true,
        'period_till' => now()->addDays(20), // >15天，应走重签而非续费
    ]);
    $this->createTestCert($order, [
        'channel' => 'api',
        'expires_at' => now()->addDays(10),
    ]);

    $order->refresh();
    $result = $this->service->willAutoRenewExecute($order, $user);

    expect($result)->toBeFalse();
});

test('will auto renew execute returns true when order days remaining within threshold', function () {
    $user = $this->createTestUser(['auto_settings' => ['auto_renew' => true, 'auto_reissue' => false]]);
    $product = $this->createTestProduct(['status' => 1, 'renew' => 1]);
    $order = $this->createTestOrder($user, $product, [
        'auto_renew' => true,
        'period_till' => now()->addDays(10), // ≤15天，走续费
    ]);
    $this->createTestCert($order, [
        'channel' => 'api',
        'expires_at' => now()->addDays(5),
    ]);

    $order->refresh();
    $result = $this->service->willAutoRenewExecute($order, $user);

    expect($result)->toBeTrue();
});

test('will auto renew execute boundary 15 days returns true', function () {
    Carbon::setTestNow('2026-07-31 12:00:00');
    $user = $this->createTestUser(['auto_settings' => ['auto_renew' => true, 'auto_reissue' => false]]);
    $product = $this->createTestProduct(['status' => 1, 'renew' => 1]);
    $order = $this->createTestOrder($user, $product, [
        'auto_renew' => true,
        'period_till' => now()->addDays(15), // 正好15天，≤15 走续费
    ]);
    $this->createTestCert($order, [
        'channel' => 'api',
        'expires_at' => now()->addDays(5),
    ]);

    $order->refresh();
    $result = $this->service->willAutoRenewExecute($order, $user);

    expect($result)->toBeTrue(); // 等于15天应该返回true（走续费）
    Carbon::setTestNow();
});

test('will auto renew execute boundary 16 days returns false', function () {
    $user = $this->createTestUser(['auto_settings' => ['auto_renew' => true, 'auto_reissue' => false]]);
    $product = $this->createTestProduct(['status' => 1, 'renew' => 1]);
    $order = $this->createTestOrder($user, $product, [
        'auto_renew' => true,
        'period_till' => now()->addDays(16), // >15天，走重签
    ]);
    $this->createTestCert($order, [
        'channel' => 'api',
        'expires_at' => now()->addDays(5),
    ]);

    $order->refresh();
    $result = $this->service->willAutoRenewExecute($order, $user);

    expect($result)->toBeFalse(); // 超过15天应该返回false（走重签）
});

// ==================== willAutoReissueExecute ====================

test('will auto reissue execute returns false when disabled', function () {
    $user = $this->createTestUser(['auto_settings' => ['auto_renew' => false, 'auto_reissue' => false]]);
    $product = $this->createTestProduct(['status' => 1]);
    $order = $this->createTestOrder($user, $product, [
        'auto_reissue' => false,
        'period_till' => now()->addDays(30),
    ]);
    $this->createTestCert($order, [
        'channel' => 'api',
        'expires_at' => now()->addDays(10), // 差20天
    ]);

    $order->refresh();
    $result = $this->service->willAutoReissueExecute($order, $user);

    expect($result)->toBeFalse();
});

test('will auto reissue execute order setting overrides user', function () {
    $user = $this->createTestUser(['auto_settings' => ['auto_renew' => false, 'auto_reissue' => true]]);
    $product = $this->createTestProduct(['status' => 1]);
    $order = $this->createTestOrder($user, $product, [
        'auto_reissue' => false, // 订单级别禁用
        'period_till' => now()->addDays(30),
    ]);
    $this->createTestCert($order, [
        'channel' => 'api',
        'expires_at' => now()->addDays(10),
    ]);

    $order->refresh();
    $result = $this->service->willAutoReissueExecute($order, $user);

    expect($result)->toBeFalse();
});

test('will auto reissue execute falls back to user setting', function () {
    $user = $this->createTestUser(['auto_settings' => ['auto_renew' => false, 'auto_reissue' => true]]);
    $product = $this->createTestProduct(['status' => 1]);
    $order = $this->createTestOrder($user, $product, [
        'auto_reissue' => null, // 回落到用户设置
        'period_till' => now()->addDays(30),
    ]);
    $this->createTestCert($order, [
        'channel' => 'api',
        'expires_at' => now()->addDays(10),
    ]);

    $order->refresh();
    $result = $this->service->willAutoReissueExecute($order, $user);

    expect($result)->toBeTrue();
});

test('will auto reissue execute returns true when product disabled but reissue enabled', function () {
    // 重签不限产品 status：产品禁用（status=0）但 reissue=1 仍应重签，与 getReissueOrders 只查 reissue==1 对齐
    $user = $this->createTestUser(['auto_settings' => ['auto_renew' => false, 'auto_reissue' => true]]);
    $product = $this->createTestProduct(['status' => 0, 'reissue' => 1]); // 产品禁用但允许重签
    $order = $this->createTestOrder($user, $product, [
        'auto_reissue' => true,
        'period_till' => now()->addDays(30),
    ]);
    $this->createTestCert($order, [
        'channel' => 'api',
        'expires_at' => now()->addDays(10),
    ]);

    $order->refresh();
    $result = $this->service->willAutoReissueExecute($order, $user);

    expect($result)->toBeTrue();
});

test('will auto reissue execute returns false when product reissue disabled', function () {
    $user = $this->createTestUser(['auto_settings' => ['auto_renew' => false, 'auto_reissue' => true]]);
    $product = $this->createTestProduct(['status' => 1, 'reissue' => 0]); // 产品不支持重签
    $order = $this->createTestOrder($user, $product, [
        'auto_reissue' => true,
        'period_till' => now()->addDays(30),
    ]);
    $this->createTestCert($order, [
        'channel' => 'api',
        'expires_at' => now()->addDays(10),
    ]);

    $order->refresh();
    $result = $this->service->willAutoReissueExecute($order, $user);

    expect($result)->toBeFalse();
});

test('will auto reissue execute returns false when order days remaining too small', function () {
    $user = $this->createTestUser(['auto_settings' => ['auto_renew' => false, 'auto_reissue' => true]]);
    $product = $this->createTestProduct(['status' => 1]);
    $order = $this->createTestOrder($user, $product, [
        'auto_reissue' => true,
        'period_till' => now()->addDays(10), // ≤15天，应走续费而非重签
    ]);
    $this->createTestCert($order, [
        'channel' => 'api',
        'expires_at' => now()->addDays(5),
    ]);

    $order->refresh();
    $result = $this->service->willAutoReissueExecute($order, $user);

    expect($result)->toBeFalse();
});

test('will auto reissue execute returns true when order days remaining exceeds threshold', function () {
    $user = $this->createTestUser(['auto_settings' => ['auto_renew' => false, 'auto_reissue' => true]]);
    $product = $this->createTestProduct(['status' => 1]);
    $order = $this->createTestOrder($user, $product, [
        'auto_reissue' => true,
        'period_till' => now()->addDays(30), // >15天，走重签
    ]);
    $this->createTestCert($order, [
        'channel' => 'api',
        'expires_at' => now()->addDays(10),
    ]);

    $order->refresh();
    $result = $this->service->willAutoReissueExecute($order, $user);

    expect($result)->toBeTrue();
});

test('will auto reissue execute boundary 15 days returns false', function () {
    Carbon::setTestNow('2026-07-31 12:00:00');
    $user = $this->createTestUser(['auto_settings' => ['auto_renew' => false, 'auto_reissue' => true]]);
    $product = $this->createTestProduct(['status' => 1]);
    $order = $this->createTestOrder($user, $product, [
        'auto_reissue' => true,
        'period_till' => now()->addDays(15), // 正好15天，≤15 不走重签
    ]);
    $this->createTestCert($order, [
        'channel' => 'api',
        'expires_at' => now()->addDays(5),
    ]);

    $order->refresh();
    $result = $this->service->willAutoReissueExecute($order, $user);

    expect($result)->toBeFalse(); // 等于15天应该返回false（走续费）
    Carbon::setTestNow();
});

test('will auto renew execute treats an expired period as renewable', function () {
    $user = $this->createTestUser(['auto_settings' => ['auto_renew' => true]]);
    $product = $this->createTestProduct(['status' => 1, 'renew' => 1]);
    $order = $this->createTestOrder($user, $product, [
        'auto_renew' => true,
        'period_till' => now()->subDays(30),
    ]);
    $order->refresh();

    expect($this->service->willAutoRenewExecute($order, $user))->toBeTrue();
});

test('will auto reissue execute rejects an expired period', function () {
    $user = $this->createTestUser(['auto_settings' => ['auto_reissue' => true]]);
    $product = $this->createTestProduct(['status' => 1, 'reissue' => 1]);
    $order = $this->createTestOrder($user, $product, [
        'auto_reissue' => true,
        'period_till' => now()->subDays(30),
    ]);
    $order->refresh();

    expect($this->service->willAutoReissueExecute($order, $user))->toBeFalse();
});

test('will auto actions honor normalized user defaults when settings are absent', function () {
    $user = $this->createTestUser(['auto_settings' => []]);
    $product = $this->createTestProduct([
        'status' => 1,
        'renew' => 1,
        'reissue' => 1,
    ]);
    $order = $this->createTestOrder($user, $product, [
        'auto_renew' => null,
        'auto_reissue' => null,
        'period_till' => now()->addDays(30),
    ]);
    $order->refresh();
    $user->auto_settings = [];
    $order->auto_renew = null;
    $order->auto_reissue = null;

    expect($this->service->willAutoRenewExecute($order, $user))->toBeFalse()
        ->and($this->service->willAutoReissueExecute($order, $user))->toBeTrue()
        ->and($this->service->isAutoRenewEnabled($order, $user))->toBeFalse();
});

test('will auto reissue execute boundary 16 days returns true', function () {
    $user = $this->createTestUser(['auto_settings' => ['auto_renew' => false, 'auto_reissue' => true]]);
    $product = $this->createTestProduct(['status' => 1]);
    $order = $this->createTestOrder($user, $product, [
        'auto_reissue' => true,
        'period_till' => now()->addDays(16), // >15天，走重签
    ]);
    $this->createTestCert($order, [
        'channel' => 'api',
        'expires_at' => now()->addDays(5),
    ]);

    $order->refresh();
    $result = $this->service->willAutoReissueExecute($order, $user);

    expect($result)->toBeTrue(); // 超过15天应该返回true（走重签）
});

// ==================== A3: 非 ssl 产品退出自动续费/重签选单 ====================
// 存量 smime/codesign/docsign 订单被默认开启的 auto_reissue 卷入重签选单，
// 对无域名验证的产品创建垃圾委托记录。A3 让 willAuto* 只对 ssl 返 true，
// 使 ExpireCommand::willBeHandledByAutoRenew / CertExpireNotificationBuilder 两处消费点
// 自动排除非 ssl（改走 cert_expire 到期提醒）。杀手：漏改 willAuto* 致「选单排除但仍被判会处理」两腿断。

test('will auto renew execute returns false for smime product (A3)', function () {
    $user = $this->createTestUser(['auto_settings' => ['auto_renew' => true, 'auto_reissue' => false]]);
    $product = $this->createTestProduct(['status' => 1, 'renew' => 1, 'product_type' => 'smime']);
    $order = $this->createTestOrder($user, $product, [
        'auto_renew' => true,
        'period_till' => now()->addDays(10), // ≤15天，本应走续费
    ]);
    $this->createTestCert($order, ['channel' => 'web', 'expires_at' => now()->addDays(5)]);
    $order->refresh();

    expect($this->service->willAutoRenewExecute($order, $user))->toBeFalse();
});

test('will auto renew execute returns false for codesign product (A3)', function () {
    $user = $this->createTestUser(['auto_settings' => ['auto_renew' => true, 'auto_reissue' => false]]);
    $product = $this->createTestProduct(['status' => 1, 'renew' => 1, 'product_type' => 'codesign']);
    $order = $this->createTestOrder($user, $product, [
        'auto_renew' => true,
        'period_till' => now()->addDays(10),
    ]);
    $this->createTestCert($order, ['channel' => 'web', 'expires_at' => now()->addDays(5)]);
    $order->refresh();

    expect($this->service->willAutoRenewExecute($order, $user))->toBeFalse();
});

test('will auto reissue execute returns false for smime product (A3)', function () {
    $user = $this->createTestUser(['auto_settings' => ['auto_renew' => false, 'auto_reissue' => true]]);
    $product = $this->createTestProduct(['status' => 1, 'reissue' => 1, 'product_type' => 'smime']);
    $order = $this->createTestOrder($user, $product, [
        'auto_reissue' => true,
        'period_till' => now()->addDays(30), // >15天，本应走重签
    ]);
    $this->createTestCert($order, ['channel' => 'web', 'expires_at' => now()->addDays(10)]);
    $order->refresh();

    expect($this->service->willAutoReissueExecute($order, $user))->toBeFalse();
});

test('will auto reissue execute returns false for codesign product (A3)', function () {
    $user = $this->createTestUser(['auto_settings' => ['auto_renew' => false, 'auto_reissue' => true]]);
    $product = $this->createTestProduct(['status' => 1, 'reissue' => 1, 'product_type' => 'codesign']);
    $order = $this->createTestOrder($user, $product, [
        'auto_reissue' => true,
        'period_till' => now()->addDays(30),
    ]);
    $this->createTestCert($order, ['channel' => 'web', 'expires_at' => now()->addDays(10)]);
    $order->refresh();

    expect($this->service->willAutoReissueExecute($order, $user))->toBeFalse();
});

test('will auto reissue execute returns false for docsign product (A3 白名单：非 ssl 一律排除)', function () {
    $user = $this->createTestUser(['auto_settings' => ['auto_renew' => false, 'auto_reissue' => true]]);
    $product = $this->createTestProduct(['status' => 1, 'reissue' => 1, 'product_type' => 'docsign']);
    $order = $this->createTestOrder($user, $product, [
        'auto_reissue' => true,
        'period_till' => now()->addDays(30),
    ]);
    $this->createTestCert($order, ['channel' => 'web', 'expires_at' => now()->addDays(10)]);
    $order->refresh();

    expect($this->service->willAutoReissueExecute($order, $user))->toBeFalse();
});

test('will auto renew execute still true for explicit ssl product_type (A3 回归护栏)', function () {
    $user = $this->createTestUser(['auto_settings' => ['auto_renew' => true, 'auto_reissue' => false]]);
    $product = $this->createTestProduct(['status' => 1, 'renew' => 1, 'product_type' => 'ssl']);
    $order = $this->createTestOrder($user, $product, [
        'auto_renew' => true,
        'period_till' => now()->addDays(10),
    ]);
    $this->createTestCert($order, ['channel' => 'web', 'expires_at' => now()->addDays(5)]);
    $order->refresh();

    expect($this->service->willAutoRenewExecute($order, $user))->toBeTrue();
});

test('will auto reissue execute still true for null product_type (A3：null 视为 ssl，模拟历史行)', function () {
    $user = $this->createTestUser(['auto_settings' => ['auto_renew' => false, 'auto_reissue' => true]]);
    $product = $this->createTestProduct(['status' => 1, 'reissue' => 1]);
    $order = $this->createTestOrder($user, $product, [
        'auto_reissue' => true,
        'period_till' => now()->addDays(30),
    ]);
    $this->createTestCert($order, ['channel' => 'web', 'expires_at' => now()->addDays(10)]);
    $order->refresh();
    // 列 NOT NULL default 'ssl'，DB 无法存 NULL；在内存把关系置 null，验证 isSSL 的兜底（null→ssl）
    $order->product->product_type = null;

    expect($this->service->willAutoReissueExecute($order, $user))->toBeTrue();
});

// ==================== checkDelegationValidity ====================

test('check delegation validity auto creates delegation when missing', function () {
    $user = $this->createTestUser();
    // 不手动创建委托记录

    $result = $this->service->checkDelegationValidity($user->id, 'example.com', 'sectigo');

    // 验证失败（无真实 DNS），但委托记录已自动创建
    expect($result)->toBeFalse();
    expect(CnameDelegation::where([
        'user_id' => $user->id,
        'zone' => 'example.com',
        'prefix' => '_pki-validation',
    ])->exists())->toBeTrue();
});

test('check delegation validity returns false when verification fails', function () {
    $user = $this->createTestUser();
    $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'prefix' => '_pki-validation',
        'valid' => true,
    ]);

    // 实际 CNAME 验证会失败（因为没有真实的 DNS 记录）
    $result = $this->service->checkDelegationValidity($user->id, 'example.com', 'sectigo');

    expect($result)->toBeFalse();
});

test('续签按统一规则选择委托域并保留 CA 前缀', function (string $domain, string $ca, bool $single, string $expectedZone, string $prefix) {
    $user = $this->createTestUser();
    $this->service->checkDelegationValidity($user->id, $domain, $ca, $single);
    expect(CnameDelegation::where(['user_id' => $user->id, 'zone' => $expectedZone, 'prefix' => $prefix])->exists())->toBeTrue();
})->with([
    ['www.example.com', 'letsencrypt', true, 'example.com', '_dnsauth'],
    ['sub.example.com', 'letsencrypt', true, 'sub.example.com', '_dnsauth'],
    ['sub.example.com', 'digicert', false, 'sub.example.com', '_dnsauth'],
    ['www.example.com', 'sectigo', true, 'example.com', '_pki-validation'],
    ['sub.example.com', 'sectigo', true, 'sub.example.com', '_pki-validation'],
    ['www.example.com', 'certum', true, 'example.com', '_certum'],
    ['www.example.com', 'certum', false, 'example.com', '_certum'],
    ['www.a.api.example.com', 'digicert', false, 'www.a.api.example.com', '_dnsauth'],
    ['*.www.example.com', 'certum', false, 'www.example.com', '_certum'],
    ['sub.example.com', 'certum', true, 'sub.example.com', '_certum'],
]);

test('Certum 续签分别检查每个子域的 CNAME，可共用一个委托目标', function (bool $shopConfigured) {
    Setting::setValue('site', 'dnsTools', []);
    $user = $this->createTestUser();
    $delegation = app(CnameDelegationService::class)->createOrGet($user->id, 'example.com', '_certum');
    $dns = Mockery::mock(DnsResolver::class);
    $dns->shouldReceive('cnameRecords')->once()->with('_certum.api.example.com')->andReturn([$delegation->target_fqdn]);
    $dns->shouldReceive('cnameRecords')->once()->with('_certum.shop.example.com')
        ->andReturn($shopConfigured ? [$delegation->target_fqdn] : []);
    app()->instance(DnsResolver::class, $dns);

    expect($this->service->checkDelegationValidity($user->id, 'api.example.com,*.shop.example.com', 'certum'))
        ->toBe($shopConfigured)
        ->and(CnameDelegation::where('user_id', $user->id)->count())->toBe(3)
        ->and(CnameDelegation::where('zone', 'api.example.com')->firstOrFail()->valid)->toBeTrue()
        ->and(CnameDelegation::where('zone', 'shop.example.com')->firstOrFail()->valid)->toBe($shopConfigured);
})->with([true, false]);

test('check delegation validity auto creates strips wildcard prefix', function () {
    $user = $this->createTestUser();

    $this->service->checkDelegationValidity($user->id, '*.example.com', 'letsencrypt');

    // 通配符应去除后按 example.com 创建
    expect(CnameDelegation::where([
        'user_id' => $user->id,
        'zone' => 'example.com',
        'prefix' => '_dnsauth',
    ])->exists())->toBeTrue();
});

test('check delegation validity skips empty domains', function () {
    $user = $this->createTestUser();

    // 没有委托记录
    $result = $this->service->checkDelegationValidity($user->id, ',,,', 'sectigo');

    // 所有域名都是空的，应该返回 true（没有需要验证的）
    expect($result)->toBeTrue();
});

test('check delegation validity trims entries and continues after empty domains', function () {
    $user = $this->createTestUser();
    $delegation = $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'prefix' => '_pki-validation',
    ]);
    $mockService = Mockery::mock(CnameDelegationService::class);
    $mockService->shouldReceive('createOrGet')
        ->once()
        ->with($user->id, 'example.com', '_pki-validation', true)
        ->andReturn($delegation);
    $mockService->shouldReceive('checkAndUpdateValidity')
        ->once()
        ->with($delegation)
        ->andReturnTrue();

    $service = new AutoRenewService($mockService);

    expect(
        $service->checkDelegationValidity(
            $user->id,
            '  ,  example.com  ',
            'sectigo'
        )
    )->toBeTrue();
});

// ==================== isAutoRenewEnabled ====================

test('is auto renew enabled order setting', function () {
    $user = $this->createTestUser(['auto_settings' => ['auto_renew' => false, 'auto_reissue' => false]]);
    $product = $this->createTestProduct();
    $order = $this->createTestOrder($user, $product, ['auto_renew' => true]);

    $result = $this->service->isAutoRenewEnabled($order, $user);

    expect($result)->toBeTrue();
});

test('is auto renew enabled falls back to user setting', function () {
    $user = $this->createTestUser(['auto_settings' => ['auto_renew' => true, 'auto_reissue' => false]]);
    $product = $this->createTestProduct();
    $order = $this->createTestOrder($user, $product, ['auto_renew' => null]);

    $result = $this->service->isAutoRenewEnabled($order, $user);

    expect($result)->toBeTrue();
});

test('is auto renew enabled returns false when both disabled', function () {
    $user = $this->createTestUser(['auto_settings' => ['auto_renew' => false, 'auto_reissue' => false]]);
    $product = $this->createTestProduct();
    $order = $this->createTestOrder($user, $product, ['auto_renew' => null]);

    $result = $this->service->isAutoRenewEnabled($order, $user);

    expect($result)->toBeFalse();
});
