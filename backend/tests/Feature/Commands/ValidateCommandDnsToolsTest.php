<?php

use App\Exceptions\ApiResponseException;
use App\Models\Cert;
use App\Models\CnameDelegation;
use App\Models\DomainValidationRecord;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Models\SettingGroup;
use App\Models\Task;
use App\Models\User;
use App\Services\Delegation\DnsResolver;
use App\Services\Notification\SystemAlert;
use App\Services\Order\Action;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

/**
 * F2-1 ValidateCommand dnsTools 全挂安全网（连续 N 建 sync）。
 */

/** 配置 site.dnsTools */
function setupDnsTools(): void
{
    $group = SettingGroup::firstOrCreate(['name' => 'site'], ['title' => '站点', 'weight' => 1]);
    Setting::updateOrCreate(
        ['group_id' => $group->id, 'key' => 'dnsTools'],
        ['type' => 'array', 'value' => ['http://dnstool1.test'], 'weight' => 0]
    );
    Setting::clearGroupCache($group->id);
    Cache::store('runtime')->flush();
}

/** dnsTools 全连接异常 */
function fakeDnsToolsDown(): void
{
    Http::preventStrayRequests(); // 硬化：漏网 URL 直接报错，与 VerifyValidationTest 对齐
    Http::fake(['dnstool1.test/*' => fn () => throw new ConnectionException('down')]);
}

/** 建一个 processing 态 txt 验证订单（validation 就绪，非委托），并预置到点的验证记录 */
function makeProcessingTxtOrder(): Order
{
    $user = User::factory()->create();
    $product = Product::factory()->create();
    $order = Order::factory()->create(['user_id' => $user->id, 'product_id' => $product->id]);
    $cert = Cert::factory()->create([
        'order_id' => $order->id,
        'status' => 'processing',
        'alternative_names' => 'example.com',
        'dcv' => ['method' => 'txt'],
        'validation' => [
            ['domain' => 'example.com', 'method' => 'txt', 'host' => '_dnsauth.example.com', 'value' => 'tok'],
        ],
    ]);
    $order->update(['latest_cert_id' => $cert->id]);

    DomainValidationRecord::create([
        'order_id' => $order->id,
        'last_check_at' => now()->subMinutes(5),
        'next_check_at' => now()->subMinute(),
    ]);

    return $order;
}

beforeEach(function () {
    Queue::fake(); // 拦截 createTask 派发的 TaskJob，只留 Task 行供断言
    setupDnsTools();
});

afterEach(function () {
    Mockery::close();
});

test('多域订单的子域快照引用根域委托 ID 时先同步', function () {
    $order = makeProcessingTxtOrder();
    $order->product->update(['ca' => 'certum', 'total_max' => 5]);
    $root = CnameDelegation::factory()->create(['user_id' => $order->user_id, 'zone' => 'example.com', 'prefix' => '_certum']);
    CnameDelegation::factory()->create(['user_id' => $order->user_id, 'zone' => 'api.example.com', 'prefix' => '_certum']);
    $order->latestCert->update([
        'alternative_names' => 'api.example.com',
        'dcv' => ['method' => 'txt', 'ca' => 'certum', 'is_delegate' => true],
        'validation' => [[
            'domain' => 'api.example.com', 'method' => 'txt', 'host' => '_certum.api', 'value' => 'token',
            'delegation_zone' => 'api.example.com', 'delegation_id' => $root->id, 'delegation_target' => $root->target_fqdn,
        ]],
    ]);
    Http::preventStrayRequests();
    Http::fake();

    $this->artisan('schedule:validate')->assertSuccessful();

    expect(Task::where('order_id', $order->id)->where('action', 'sync')->exists())->toBeTrue()
        ->and(Task::where('order_id', $order->id)->where('action', 'revalidate')->exists())->toBeFalse()
        ->and($root->fresh()->valid)->toBeTrue();
    Http::assertNothingSent();
});

test('保留的非 SAN 记录不影响委托验证，缺少必需 SAN 时仍先同步', function (string $domains, bool $verified) {
    $order = makeProcessingTxtOrder();
    $order->product->update(['ca' => 'certum', 'total_max' => 5]);
    $delegation = CnameDelegation::factory()->create([
        'user_id' => $order->user_id, 'zone' => 'example.com', 'prefix' => '_certum',
    ]);
    $target = $delegation->target_fqdn;
    $order->latestCert->update([
        'alternative_names' => $domains,
        'dcv' => ['method' => 'txt', 'ca' => 'certum', 'is_delegate' => true],
        'validation' => [
            [
                'domain' => 'outside.example.com', 'method' => 'txt', 'is_delegate' => false,
                'value' => str_contains($domains, 'outside.example.com') ? 'STALE' : null,
            ],
            [
                'domain' => 'example.com', 'method' => 'txt', 'host' => '_certum', 'value' => 'TOKEN',
                'delegation_zone' => 'example.com', 'delegation_id' => $delegation->id,
                'delegation_target' => $target, 'auto_txt_written' => true,
            ],
        ],
    ]);
    Http::preventStrayRequests();
    Http::fake(['dnstool1.test/*' => function ($request) use ($target) {
        $records = match ([$request['domain'], $request['type']]) {
            ['_certum.example.com', 'CNAME'] => [['name' => '_certum.example.com', 'type' => 'CNAME', 'value' => $target]],
            [$target, 'TXT'] => [['name' => $target, 'type' => 'TXT', 'value' => 'TOKEN']],
            default => throw new LogicException('不应查询此 DNS 记录'),
        };

        return Http::response(['code' => 1, 'data' => ['records' => $records]]);
    }]);

    $this->artisan('schedule:validate')->assertSuccessful();

    expect(Task::where('order_id', $order->id)->where('action', 'revalidate')->exists())->toBe($verified)
        ->and(Task::where('order_id', $order->id)->where('action', 'sync')->exists())->toBe(! $verified);
})->with([
    '必需记录齐全' => ['example.com', true],
    '必需记录缺失' => ['example.com,missing.example.com', false],
    '必需记录已解绑' => ['example.com,outside.example.com', false],
]);

// N 安全网：连续 3 轮 infra-down 后建 sync；未达 3 不建
test('dnsTools 全挂 + 本地不可判定 → 连续 3 轮后建 sync 任务，未达不建', function () {
    fakeDnsToolsDown();
    // 本地不可判定
    $resolver = Mockery::mock(DnsResolver::class);
    $resolver->shouldReceive('queryRecords')->andReturn([]);
    app()->instance(DnsResolver::class, $resolver);

    $order = makeProcessingTxtOrder();

    $runDue = function () use ($order) {
        DomainValidationRecord::where('order_id', $order->id)->update(['next_check_at' => now()->subMinute()]);
        $this->artisan('schedule:validate')->assertSuccessful();
    };

    // 第 1、2 轮：不建 sync
    $runDue();
    expect(Task::where('order_id', $order->id)->where('action', 'sync')->exists())->toBeFalse();
    $runDue();
    expect(Task::where('order_id', $order->id)->where('action', 'sync')->exists())->toBeFalse();

    // 第 3 轮：达阈值 → 建 sync
    $runDue();
    expect(Task::where('order_id', $order->id)->where('action', 'sync')->exists())->toBeTrue();
});

// 护栏：dnsTools 应答但校验失败（code=0 无 infra-down）→ 不建 sync、不计数
test('dnsTools 应答但校验失败 → 多轮也不建 sync（回归护栏）', function () {
    Http::fake(['dnstool1.test/*' => Http::response(['code' => 1, 'data' => ['records' => []]], 200)]);
    $resolver = Mockery::mock(DnsResolver::class);
    $resolver->shouldReceive('queryRecords')->times(4)->andReturn([]);
    app()->instance(DnsResolver::class, $resolver);

    $order = makeProcessingTxtOrder();

    $runDue = function () use ($order) {
        DomainValidationRecord::where('order_id', $order->id)->update(['next_check_at' => now()->subMinute()]);
        $this->artisan('schedule:validate')->assertSuccessful();
    };

    $runDue();
    $runDue();
    $runDue();
    $runDue();

    expect(Task::where('order_id', $order->id)->where('action', 'sync')->exists())->toBeFalse();
});

test('dnsTools 未配置且本地未命中 → 不按节点故障累计 sync 安全网', function () {
    $siteGroup = SettingGroup::where('name', 'site')->firstOrFail();
    $dnsTools = Setting::where('group_id', $siteGroup->id)
        ->where('key', 'dnsTools')
        ->firstOrFail();
    $dnsTools->value = [];
    $dnsTools->save();
    Setting::clearGroupCache($siteGroup->id);
    Cache::store('runtime')->flush();
    Http::preventStrayRequests();

    $resolver = Mockery::mock(DnsResolver::class);
    $resolver->shouldReceive('queryRecords')->times(4)->andReturn([]);
    app()->instance(DnsResolver::class, $resolver);

    $order = makeProcessingTxtOrder();

    for ($i = 0; $i < 4; $i++) {
        DomainValidationRecord::where('order_id', $order->id)->update(['next_check_at' => now()->subMinute()]);
        $this->artisan('schedule:validate')->assertSuccessful();
    }

    expect(Task::where('order_id', $order->id)->where('action', 'sync')->exists())->toBeFalse()
        ->and(Cache::store('runtime')->has("validate:dnstools_down:{$order->id}"))->toBeFalse();
    Http::assertNothingSent();
});

test('dnsTools 持续全挂也不发送管理员告警', function () {
    $alert = Mockery::mock(SystemAlert::class);
    $alert->shouldNotReceive('send');
    $alert->shouldNotReceive('clearDedupe');
    app()->instance(SystemAlert::class, $alert);

    fakeDnsToolsDown();
    $resolver = Mockery::mock(DnsResolver::class);
    $resolver->shouldReceive('queryRecords')->andReturn([]);
    app()->instance(DnsResolver::class, $resolver);

    $order = makeProcessingTxtOrder();

    for ($i = 0; $i < 6; $i++) {
        DomainValidationRecord::where('order_id', $order->id)->update(['next_check_at' => now()->subMinute()]);
        $this->artisan('schedule:validate')->assertSuccessful();
    }
});

test('邮箱验证不请求 dnsTools 而是直接创建 sync 任务读取 CA 状态', function () {
    Http::preventStrayRequests();

    $user = User::factory()->create();
    $product = Product::factory()->create();
    $order = Order::factory()->create(['user_id' => $user->id, 'product_id' => $product->id]);
    $cert = Cert::factory()->create([
        'order_id' => $order->id,
        'status' => 'processing',
        'dcv' => ['method' => 'admin'],
        'validation' => [
            ['domain' => 'example.com', 'method' => 'admin', 'email' => 'admin@example.com'],
        ],
    ]);
    $order->update(['latest_cert_id' => $cert->id]);
    DomainValidationRecord::create([
        'order_id' => $order->id,
        'last_check_at' => now()->subMinutes(5),
        'next_check_at' => now()->subMinute(),
    ]);

    $this->artisan('schedule:validate')->assertSuccessful();

    Http::assertNothingSent();
    expect(Task::where('order_id', $order->id)->where('action', 'sync')->exists())->toBeTrue();
});

test('Certum 委托在 schedule:validate 校验通过时同步刷新委托 valid 与 proxy_domain', function () {
    $delegationGroup = SettingGroup::firstOrCreate(['name' => 'delegation'], ['title' => '委托', 'weight' => 2]);
    Setting::updateOrCreate(
        ['group_id' => $delegationGroup->id, 'key' => 'delegationDomain'],
        ['type' => 'string', 'value' => 'proxy.example.com', 'weight' => 1]
    );
    Setting::updateOrCreate(
        ['group_id' => $delegationGroup->id, 'key' => 'delegationProvider1'],
        ['type' => 'array', 'value' => [
            'domain' => 'proxy.example.com',
            'provider' => 'cloudflare',
            'apiToken' => 'tok',
            'zoneId' => 'zid',
        ], 'weight' => 2]
    );
    Setting::clearGroupCache($delegationGroup->id);
    Cache::store('runtime')->flush();

    $order = makeProcessingTxtOrder();
    $order->product->update(['ca' => 'certum', 'total_max' => 1]);
    $delegation = CnameDelegation::factory()->create([
        'user_id' => $order->user_id,
        'zone' => 'example.com',
        'prefix' => '_certum',
        'proxy_domain' => 'proxy.example.com',
        'valid' => false,
        'fail_count' => 2,
    ]);
    $target = $delegation->target_fqdn;
    $order->latestCert->update([
        'alternative_names' => 'example.com',
        'dcv' => ['method' => 'txt', 'ca' => 'certum', 'is_delegate' => true],
        'validation' => [[
            'domain' => 'example.com',
            'method' => 'txt',
            'host' => '_certum',
            'value' => 'TOKEN',
            'delegation_zone' => 'example.com',
            'delegation_id' => $delegation->id,
            'delegation_target' => $target,
            'auto_txt_written' => true,
        ]],
    ]);

    Http::preventStrayRequests();
    Http::fake(['dnstool1.test/*' => function ($request) use ($target) {
        $records = match ([$request['domain'], $request['type']]) {
            ['_certum.example.com', 'CNAME'] => [['name' => '_certum.example.com', 'type' => 'CNAME', 'value' => $target]],
            [$target, 'TXT'] => [['name' => $target, 'type' => 'TXT', 'value' => 'TOKEN']],
            default => [],
        };

        return Http::response(['code' => 1, 'data' => ['records' => $records]]);
    }]);
    // probeCnameViaDnsTools 走原生 Guzzle（不被 Http::fake 拦截），由本地 DnsResolver 桩提供确定性 CNAME 观测
    $resolver = Mockery::mock(DnsResolver::class);
    $resolver->shouldReceive('cnameRecords')->with('_certum.example.com')->andReturn([$target]);
    app()->instance(DnsResolver::class, $resolver);

    $this->artisan('schedule:validate')->assertSuccessful();

    $delegation->refresh();
    expect($delegation->valid)->toBeTrue()
        ->and($delegation->fail_count)->toBe(0)
        ->and(Task::where('order_id', $order->id)->where('action', 'revalidate')->exists())->toBeTrue();
});

test('首次派发 delegation TXT 写入任务时延后 1 分钟再校验，上次失败后走正常校验与退避', function () {
    $delegationGroup = SettingGroup::firstOrCreate(['name' => 'delegation'], ['title' => '委托', 'weight' => 2]);
    Setting::updateOrCreate(
        ['group_id' => $delegationGroup->id, 'key' => 'delegationDomain'],
        ['type' => 'string', 'value' => 'proxy.example.com', 'weight' => 1]
    );
    Setting::updateOrCreate(
        ['group_id' => $delegationGroup->id, 'key' => 'delegationProvider1'],
        ['type' => 'array', 'value' => [
            'domain' => 'proxy.example.com',
            'provider' => 'cloudflare',
            'apiToken' => 'tok',
            'zoneId' => 'zid',
        ], 'weight' => 2]
    );
    Setting::clearGroupCache($delegationGroup->id);
    Cache::store('runtime')->flush();

    $order = makeProcessingTxtOrder();
    $order->product->update(['ca' => 'certum', 'total_max' => 1]);
    $delegation = CnameDelegation::factory()->create([
        'user_id' => $order->user_id,
        'zone' => 'example.com',
        'prefix' => '_certum',
        'proxy_domain' => 'proxy.example.com',
        'valid' => false,
    ]);
    $target = $delegation->target_fqdn;
    $order->latestCert->update([
        'alternative_names' => 'example.com',
        'dcv' => ['method' => 'txt', 'ca' => 'certum', 'is_delegate' => true],
        'validation' => [[
            'domain' => 'example.com',
            'method' => 'txt',
            'host' => '_certum',
            'value' => 'TOKEN',
            'delegation_zone' => 'example.com',
            'delegation_id' => $delegation->id,
            'delegation_target' => $target,
        ]],
    ]);

    Http::preventStrayRequests();
    Http::fake();

    // 首轮：派发 delegation 任务，不发 DNS 查询，next_check_at 仅延后 ~1 分钟
    $this->artisan('schedule:validate')->assertSuccessful();

    $firstTask = Task::where('order_id', $order->id)->where('action', 'delegation')->first();
    $record = DomainValidationRecord::where('order_id', $order->id)->firstOrFail();
    expect($firstTask)->not->toBeNull()
        ->and($record->next_check_at->between(now()->addSeconds(45), now()->addSeconds(75)))->toBeTrue();
    Http::assertNothingSent();

    // 模拟上次 delegation 失败，次轮应不再走 1 分钟短重试，而是走正常校验 + 退避
    $firstTask->update(['status' => 'failed']);
    $record->forceFill([
        'created_at' => now()->subMinutes(10),
        'next_check_at' => now()->subMinute(),
    ])->save();
    Http::fake(['dnstool1.test/*' => Http::response(['code' => 1, 'data' => ['records' => []]])]);
    $resolver = Mockery::mock(DnsResolver::class);
    $resolver->shouldReceive('queryRecords')->andReturn([]);
    $resolver->shouldReceive('cnameRecords')->andReturn([]);
    app()->instance(DnsResolver::class, $resolver);

    $this->artisan('schedule:validate')->assertSuccessful();

    $record->refresh();
    expect(Task::where('order_id', $order->id)->where('action', 'delegation')->count())->toBe(2)
        ->and($record->next_check_at->greaterThan(now()->addMinutes(5)))->toBeTrue();
});

test('SSL 内容验证订单 validation 为 NULL 时进入 schedule:validate 触发同步，S/MIME 不进入', function () {
    $user = User::factory()->create();
    $product = Product::factory()->create();

    $sslOrder = Order::factory()->create(['user_id' => $user->id, 'product_id' => $product->id]);
    $sslCert = Cert::factory()->create([
        'order_id' => $sslOrder->id,
        'status' => 'processing',
        'dcv' => ['method' => 'TXT'],
        'validation' => null,
    ]);
    $sslOrder->update(['latest_cert_id' => $sslCert->id]);
    DomainValidationRecord::create([
        'order_id' => $sslOrder->id,
        'last_check_at' => now()->subMinutes(5),
        'next_check_at' => now()->subMinute(),
    ]);

    $smimeOrder = Order::factory()->create(['user_id' => $user->id, 'product_id' => $product->id]);
    $smimeCert = Cert::factory()->create([
        'order_id' => $smimeOrder->id,
        'status' => 'processing',
        'dcv' => ['method' => 'email'],
        'validation' => null,
    ]);
    $smimeOrder->update(['latest_cert_id' => $smimeCert->id]);

    $action = Mockery::mock(Action::class)->makePartial();
    $action->shouldReceive('sync')->once()->with($sslOrder->id, true);
    app()->instance(Action::class, $action);

    $this->artisan('schedule:validate')
        ->expectsOutputToContain('待验证订单数量: 1')
        ->assertSuccessful();
});

test('单笔订单验证抛未预期异常时写 Log::error 并推进退避，不阻断后续订单', function () {
    $brokenOrder = makeProcessingTxtOrder();
    $brokenOrder->latestCert->update([
        'dcv' => ['method' => 'txt'],
        'validation' => [],
    ]);
    $brokenRecord = DomainValidationRecord::where('order_id', $brokenOrder->id)->firstOrFail();
    $brokenRecord->forceFill([
        'created_at' => now()->subMinutes(10),
        'next_check_at' => now()->subMinute(),
    ])->save();

    $normalOrder = makeProcessingTxtOrder();
    $normalOrder->latestCert->update([
        'status' => 'approving',
        'dcv' => ['method' => 'admin'],
        'validation' => [['domain' => 'example.com', 'method' => 'admin', 'email' => 'admin@example.com']],
    ]);

    $action = Mockery::mock(Action::class)->makePartial();
    $action->shouldReceive('isValidationReady')
        ->once()
        ->andThrow(new RuntimeException('boom broken order'));
    app()->instance(Action::class, $action);

    Log::spy();

    $this->artisan('schedule:validate')->assertSuccessful();

    $brokenRecord->refresh();
    expect($brokenRecord->next_check_at->greaterThan(now()->addMinutes(5)))->toBeTrue()
        ->and(Task::where('order_id', $normalOrder->id)->where('action', 'sync')->exists())->toBeTrue();

    Log::shouldHaveReceived('error')->once()->withArgs(function (string $message, array $context) use ($brokenOrder) {
        return $message === '定时验证订单处理异常'
            && ($context['order_id'] ?? null) === $brokenOrder->id
            && ($context['error'] ?? null) === 'boom broken order';
    });
});

test('单笔订单抛出 ApiResponseException 时提取 getApiResponse msg 写入日志并推进退避', function () {
    $order = makeProcessingTxtOrder();
    $record = DomainValidationRecord::where('order_id', $order->id)->firstOrFail();
    $record->forceFill([
        'created_at' => now()->subMinutes(10),
        'next_check_at' => now()->subMinute(),
    ])->save();

    $action = Mockery::mock(Action::class)->makePartial();
    $action->shouldReceive('isValidationReady')
        ->once()
        ->andThrow(new ApiResponseException('上游验证状态异常'));
    app()->instance(Action::class, $action);

    Log::spy();

    $this->artisan('schedule:validate')->assertSuccessful();

    $record->refresh();
    expect($record->next_check_at->greaterThan(now()->addMinutes(5)))->toBeTrue();
    Log::shouldHaveReceived('error')->once()->withArgs(function (string $message, array $context) use ($order) {
        return $message === '定时验证订单处理异常'
            && ($context['order_id'] ?? null) === $order->id
            && ($context['error'] ?? null) === '上游验证状态异常';
    });
});
