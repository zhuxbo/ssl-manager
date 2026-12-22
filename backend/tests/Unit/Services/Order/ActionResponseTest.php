<?php

use App\Exceptions\ApiResponseException;
use App\Models\Callback;
use App\Models\Cert;
use App\Models\CnameDelegation;
use App\Models\DomainValidationRecord;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Models\SettingGroup;
use App\Models\Task;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Notification\NotificationCenter;
use App\Services\Order\Action;
use App\Services\Order\Api\Api;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;
use Tests\Traits\CreatesTestData;

uses(TestCase::class, CreatesTestData::class, RefreshDatabase::class)->group('database');

beforeEach(function () {
    Cache::flush();
    Queue::fake();
    $this->configureTestDelegationProxyDomain();
    $this->orderMutationAction = app(Action::class);
});

afterEach(function () {
    Carbon::setTestNow();
});

function orderMutationSuccess(Closure $callback): array
{
    try {
        $callback();
        test()->fail('期望 Action 返回成功响应');
    } catch (ApiResponseException $e) {
        $response = $e->getApiResponse();
        if ($response['code'] !== 1) {
            test()->fail(json_encode($response, JSON_UNESCAPED_UNICODE));
        }

        return $response;
    }

    return [];
}

function orderMutationError(Closure $callback, string $message): array
{
    try {
        $callback();
        test()->fail('期望 Action 返回错误响应');
    } catch (ApiResponseException $e) {
        $response = $e->getApiResponse();
        expect($response['code'])->toBe(0)
            ->and($response['msg'])->toBe($message);

        return $response;
    }

    return [];
}

function orderMutationFixture(
    string $status = 'processing',
    array $orderAttributes = [],
    array $certAttributes = [],
    array $productAttributes = [],
): array {
    $user = User::factory()->create();
    $product = Product::factory()->create(array_merge([
        'source' => 'default',
        'product_type' => Product::TYPE_SSL,
        'validation_type' => 'dv',
    ], $productAttributes));
    $order = Order::factory()->create(array_merge([
        'user_id' => $user->id,
        'product_id' => $product->id,
    ], $orderAttributes));
    $cert = Cert::factory()->create(array_merge([
        'order_id' => $order->id,
        'status' => $status,
    ], $certAttributes));
    $order->update(['latest_cert_id' => $cert->id]);

    return [$order->fresh(), $cert, $product, $user];
}

function injectOrderMutationApi(Action $action, Api $api): void
{
    $reflection = new ReflectionClass($action);
    $property = $reflection->getProperty('api');
    $property->setAccessible(true);
    $property->setValue($action, $api);
}

function enableOrderMutationAutoRefund(): void
{
    $group = SettingGroup::firstOrCreate(
        ['name' => 'site'],
        ['title' => 'Site', 'weight' => 1],
    );
    Setting::updateOrCreate(
        ['group_id' => $group->id, 'key' => 'autoRefundOnSync'],
        ['type' => 'boolean', 'value' => true, 'weight' => 0],
    );
    Setting::setValue('site', 'autoRefundOnSync', true);
}

function invokeOrderMutationImportItem(Action $action, array $item, string $source, string $type): void
{
    $method = new ReflectionMethod($action, 'importProductItem');
    $method->setAccessible(true);
    $method->invoke($action, $item, $source, $type);
}

test('importProductItem update 精确过滤空值并保存可覆盖字段和成本', function () {
    $product = Product::factory()->create([
        'source' => 'mutation-import',
        'api_id' => 'UPDATE-1',
        'name' => '',
        'remark' => '',
        'brand' => 'local-brand',
        'weight' => 0,
        'periods' => [12],
        'alternative_name_types' => ['standard', 'wildcard'],
        'validation_methods' => ['dns', 'delegation'],
        'cost' => [
            'price' => ['12' => '50.00'],
            'alternative_standard_price' => ['12' => '5.00'],
            'alternative_wildcard_price' => ['12' => '10.00'],
        ],
    ]);

    invokeOrderMutationImportItem($this->orderMutationAction, [
        'code' => 'UPDATE-1',
        'name' => 'Upstream Exact Name',
        'remark' => 'Upstream exact remark',
        'brand' => null,
        'weight' => 9,
        'validation_methods' => ['email'],
        'cost' => [
            'price' => ['12' => '66.00'],
            'alternative_standard_price' => ['12' => '6.00'],
            'alternative_wildcard_price' => ['12' => '12.00'],
        ],
    ], 'mutation-import', 'update');

    $product->refresh();
    expect($product->name)->toBe('Upstream Exact Name')
        ->and($product->remark)->toBe('Upstream exact remark')
        ->and($product->brand)->toBe('local-brand')
        ->and($product->weight)->toBe(9)
        ->and($product->validation_methods)->toBe(['email', 'delegation'])
        ->and($product->cost)->toBe([
            'price' => ['12' => '66.00'],
            'alternative_standard_price' => ['12' => '6.00'],
            'alternative_wildcard_price' => ['12' => '12.00'],
        ]);
});

test('importProductItem new 精确准备必填默认值并持久化成本', function () {
    invokeOrderMutationImportItem($this->orderMutationAction, [
        'code' => 'CREATE-1',
        'brand' => 'sectigo',
        'ca' => 'Sectigo',
        'product_type' => Product::TYPE_ACME,
        'validation_type' => 'dv',
        'periods' => [12],
        'cost' => ['price' => ['12' => '77.00']],
    ], 'mutation-import', 'new');

    $product = Product::where('source', 'mutation-import')->where('api_id', 'CREATE-1')->sole();
    expect($product->only([
        'code',
        'api_id',
        'source',
        'name',
        'brand',
        'ca',
        'product_type',
        'validation_type',
        'periods',
        'encryption_alg',
        'signature_digest_alg',
        'common_name_types',
        'alternative_name_types',
        'validation_methods',
        'standard_min',
        'standard_max',
        'wildcard_min',
        'wildcard_max',
        'total_min',
        'total_max',
    ]))->toBe([
        'code' => 'CREATE-1',
        'api_id' => 'CREATE-1',
        'source' => 'mutation-import',
        'name' => 'Sectigo_CREATE-1',
        'brand' => 'sectigo',
        'ca' => 'Sectigo',
        'product_type' => Product::TYPE_ACME,
        'validation_type' => 'dv',
        'periods' => [12],
        'encryption_alg' => [],
        'signature_digest_alg' => [],
        'common_name_types' => [],
        'alternative_name_types' => [],
        'validation_methods' => [],
        'standard_min' => 0,
        'standard_max' => 0,
        'wildcard_min' => 0,
        'wildcard_max' => 0,
        'total_min' => 0,
        'total_max' => 0,
    ])->and($product->cost)->toBe(['price' => ['12' => '77.00']]);
});

test('importProduct 必须同时满足成功码和非空数据才导入', function () {
    $product = Product::factory()->create([
        'source' => 'mutation-import',
        'api_id' => 'IGNORED-CODE-ZERO',
        'weight' => 0,
    ]);
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('getProducts')
        ->once()
        ->with('mutation-import', '', '')
        ->andReturn([
            'code' => 0,
            'data' => [['code' => 'IGNORED-CODE-ZERO', 'weight' => 9]],
        ]);
    injectOrderMutationApi($this->orderMutationAction, $api);

    orderMutationError(
        fn () => $this->orderMutationAction->importProduct('mutation-import', '', '', 'update'),
        '没有获取到产品',
    );

    expect($product->fresh()->weight)->toBe(0);
});

test('importProductItem update 不会为本地未启用的产品错误追加 delegation', function () {
    $product = Product::factory()->create([
        'source' => 'mutation-import',
        'api_id' => 'NO-DELEGATION',
        'validation_methods' => ['email'],
    ]);

    invokeOrderMutationImportItem($this->orderMutationAction, [
        'code' => 'NO-DELEGATION',
        'validation_methods' => ['email'],
    ], 'mutation-import', 'update');

    expect($product->fresh()->validation_methods)->toBe(['email']);
});

test('importProductItem update 依赖完整请求验证链拒绝非法周期', function () {
    $product = Product::factory()->create([
        'source' => 'mutation-import',
        'api_id' => 'INVALID-UPDATE',
        'product_type' => Product::TYPE_SSL,
        'periods' => [12],
    ]);

    $response = orderMutationError(
        fn () => invokeOrderMutationImportItem($this->orderMutationAction, [
            'code' => 'INVALID-UPDATE',
            'periods' => [2],
        ], 'mutation-import', 'update'),
        '产品数据验证失败',
    );

    expect($response['errors'])->toHaveKey('periods.0')
        ->and($product->fresh()->periods)->toBe([12]);
});

test('sync 锁内重读会保护每一种终态及全部国密敏感字段', function () {
    foreach (['cancelled', 'revoked', 'renewed', 'reissued', 'archived'] as $terminalStatus) {
        [$order, $cert] = orderMutationFixture('processing', [], [
            'enc_cert' => 'local-cert',
            'enc_key' => 'local-key',
            'enc_key2' => 'local-key2',
        ]);
        $api = Mockery::mock(Api::class);
        $api->shouldReceive('get')->once()->with($order->id)->andReturnUsing(function () use ($cert, $terminalStatus) {
            Cert::where('id', $cert->id)->update(['status' => $terminalStatus]);

            return [
                'code' => 1,
                'data' => [
                    'status' => 'active',
                    'enc_cert' => 'stale-cert',
                    'enc_key' => 'stale-key',
                    'enc_key2' => 'stale-key2',
                    'vendor_id' => 'metadata-still-syncs',
                ],
            ];
        });
        injectOrderMutationApi($this->orderMutationAction, $api);

        orderMutationSuccess(fn () => $this->orderMutationAction->sync($order->id));

        $fresh = $cert->fresh();
        expect($fresh->status)->toBe($terminalStatus)
            ->and($fresh->enc_cert)->toBe('local-cert')
            ->and($fresh->enc_key)->toBe('local-key')
            ->and($fresh->enc_key2)->toBe('local-key2')
            ->and($fresh->vendor_id)->toBe('metadata-still-syncs');
    }
});

test('sync 强制模式会在锁内保护每一种既有终态', function () {
    foreach (['cancelled', 'revoked', 'renewed', 'reissued', 'archived'] as $terminalStatus) {
        [$order, $cert] = orderMutationFixture($terminalStatus);
        $api = Mockery::mock(Api::class);
        $api->shouldReceive('get')->once()->with($order->id)->andReturn([
            'code' => 1,
            'data' => ['status' => 'active', 'vendor_id' => 'terminal-metadata'],
        ]);
        injectOrderMutationApi($this->orderMutationAction, $api);

        $this->orderMutationAction->sync($order->id, true);

        expect($cert->fresh()->status)->toBe($terminalStatus)
            ->and($cert->fresh()->vendor_id)->toBe('terminal-metadata');
    }
});

test('sync 精确合并订单资料并计算 SAN 数量和 12 月 plus 有效期', function () {
    Carbon::setTestNow('2026-07-31 12:00:00');
    $issuedAt = Carbon::parse('2026-08-01 00:00:00')->timestamp;
    $expiresAt = Carbon::parse('2027-07-27 23:59:59')->timestamp;
    [$order, $cert] = orderMutationFixture('processing', [
        'period' => 12,
        'plus' => 1,
        'period_from' => null,
        'period_till' => null,
        'purchased_standard_count' => 0,
        'purchased_wildcard_count' => 0,
        'contact' => ['first_name' => 'Local', 'email' => 'old@example.test'],
        'organization' => ['name' => 'Local Ltd', 'country' => 'CN'],
    ], [
        'dcv' => [['domain' => 'example.test', 'method' => 'delegation']],
        'validation' => [['domain' => 'old.example.test', 'method' => 'dns', 'verified' => 1]],
    ]);
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('get')->once()->with($order->id)->andReturn([
        'code' => 1,
        'data' => [
            'status' => 'approving',
            'contact' => ['email' => 'new@example.test', 'phone' => '13800000000'],
            'organization' => ['name' => 'Upstream Ltd', 'city' => 'Shenzhen'],
            'alternative_names' => 'www.example.test,*.example.test,api.example.test',
            'issued_at' => $issuedAt,
            'expires_at' => $expiresAt,
        ],
    ]);
    injectOrderMutationApi($this->orderMutationAction, $api);

    $this->orderMutationAction->sync($order->id, true);

    $order->refresh();
    $cert->refresh();
    expect($order->contact)->toBe([
        'first_name' => 'Local',
        'email' => 'new@example.test',
        'phone' => '13800000000',
    ])->and($order->organization)->toBe([
        'name' => 'Upstream Ltd',
        'country' => 'CN',
        'city' => 'Shenzhen',
    ])->and($order->purchased_standard_count)->toBe(2)
        ->and($order->purchased_wildcard_count)->toBe(1)
        ->and($order->period_from->timestamp)->toBe($issuedAt)
        ->and($order->period_till->timestamp)->toBe($issuedAt + 395 * 86400 - 1)
        ->and($cert->status)->toBe('approving')
        ->and($cert->standard_count)->toBe(2)
        ->and($cert->wildcard_count)->toBe(1)
        ->and($cert->dcv)->toBe([['domain' => 'example.test', 'method' => 'delegation']])
        ->and($cert->validation)->toBe([['domain' => 'old.example.test', 'method' => 'dns', 'verified' => 1]]);
});

test('sync 只有 issued_at 和 expires_at 同时存在且订单未起期才设置有效期', function (
    bool $hasExistingPeriod,
    bool $hasIssuedAt,
    bool $hasExpiresAt,
    bool $shouldSet,
) {
    $issuedAt = Carbon::parse('2026-08-01 00:00:00')->timestamp;
    $expiresAt = Carbon::parse('2027-08-01 00:00:00')->timestamp;
    [$order] = orderMutationFixture('processing', [
        'period_from' => $hasExistingPeriod ? '2025-01-02 03:04:05' : null,
        'period_till' => $hasExistingPeriod ? '2026-01-02 03:04:05' : null,
    ]);
    $data = ['status' => 'processing'];
    $hasIssuedAt && $data['issued_at'] = $issuedAt;
    $hasExpiresAt && $data['expires_at'] = $expiresAt;
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('get')->once()->andReturn(['code' => 1, 'data' => $data]);
    injectOrderMutationApi($this->orderMutationAction, $api);

    $this->orderMutationAction->sync($order->id, true);

    $fresh = $order->fresh();
    if ($shouldSet) {
        expect($fresh->period_from->timestamp)->toBe($issuedAt)
            ->and($fresh->period_till->timestamp)->toBe($expiresAt);
    } elseif ($hasExistingPeriod) {
        expect($fresh->period_from->toDateTimeString())->toBe('2025-01-02 03:04:05')
            ->and($fresh->period_till->toDateTimeString())->toBe('2026-01-02 03:04:05');
    } else {
        expect($fresh->period_from)->toBeNull()
            ->and($fresh->period_till)->toBeNull();
    }
})->with([
    'both values initialize' => [false, true, true, true],
    'missing issued_at does not initialize' => [false, false, true, false],
    'missing expires_at does not initialize' => [false, true, false, false],
    'existing period is authoritative' => [true, true, true, false],
]);

test('sync 防抖窗口在第十秒精确过期', function () {
    Carbon::setTestNow('2026-07-31 12:00:00');
    [$order, $cert] = orderMutationFixture('active');
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('get')->twice()->andReturn(
        ['code' => 1, 'data' => ['status' => 'active', 'vendor_id' => 'first']],
        ['code' => 1, 'data' => ['status' => 'active', 'vendor_id' => 'second']],
    );
    injectOrderMutationApi($this->orderMutationAction, $api);

    $this->orderMutationAction->sync($order->id, true);
    $this->travel(9)->seconds();
    $this->orderMutationAction->sync($order->id, true);
    expect($cert->fresh()->vendor_id)->toBe('first');

    $this->travel(1)->second();
    $this->orderMutationAction->sync($order->id, true);
    expect($cert->fresh()->vendor_id)->toBe('second');
});

test('sync 吊销精确派发通知、回调并只清理指定任务', function (?string $expiresAt, string $expectedExpiry) {
    [$order, $cert, $product, $user] = orderMutationFixture('active', [], [
        'action' => 'renew',
        'common_name' => 'revoked.example.test',
        'expires_at' => $expiresAt,
        'last_cert_id' => null,
    ], [
        'product_type' => Product::TYPE_CODESIGN,
    ]);
    Callback::create([
        'user_id' => $user->id,
        'url' => 'https://callback.example.test/order',
        'token' => 'callback-token',
        'status' => 1,
    ]);
    foreach (['commit', 'sync', 'revalidate', 'cancel'] as $action) {
        Task::factory()->create(['order_id' => $order->id, 'action' => $action, 'status' => 'stopped']);
    }
    $captured = [];
    $notificationCenter = Mockery::mock(NotificationCenter::class);
    $notificationCenter->shouldReceive('dispatch')->once()->andReturnUsing(function ($intent) use (&$captured) {
        $captured[] = $intent;
    });
    app()->instance(NotificationCenter::class, $notificationCenter);
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('get')->once()->with($order->id)->andReturn([
        'code' => 1,
        'data' => ['status' => 'revoked', 'vendor_id' => 'revoked-upstream'],
    ]);
    injectOrderMutationApi($this->orderMutationAction, $api);

    orderMutationSuccess(fn () => $this->orderMutationAction->sync($order->id));

    expect($cert->fresh()->status)->toBe('revoked')
        ->and($cert->fresh()->vendor_id)->toBe('revoked-upstream')
        ->and($captured)->toHaveCount(1)
        ->and($captured[0]->code)->toBe('cert_revoked')
        ->and($captured[0]->notifiableType)->toBe('user')
        ->and($captured[0]->notifiableId)->toBe($user->id)
        ->and($captured[0]->context)->toBe([
            'common_name' => 'revoked.example.test',
            'expires_at' => $expectedExpiry,
            'order_id' => $order->id,
            'is_successor' => false,
            'product_type' => Product::TYPE_CODESIGN,
        ])
        ->and(Task::where('order_id', $order->id)->orderBy('action')->pluck('action')->all())->toBe(['callback', 'cancel']);
})->with([
    '有到期日' => ['2027-02-03 12:34:56', '2027-02-03'],
    '无到期日' => [null, ''],
]);

test('sync 自动退款精确落账、回调并只清理指定任务', function () {
    Carbon::setTestNow('2026-07-31 14:15:16');
    enableOrderMutationAutoRefund();
    [$order, $cert, $product, $user] = orderMutationFixture('processing', [
        'amount' => '123.45',
    ], [
        'action' => 'new',
        'amount' => '123.45',
    ]);
    $user->update(['balance' => '123.45']);
    Transaction::create([
        'user_id' => $user->id,
        'type' => 'order',
        'transaction_id' => $order->id,
        'amount' => '-123.45',
        'standard_count' => 1,
        'wildcard_count' => 0,
    ]);
    Callback::create([
        'user_id' => $user->id,
        'url' => 'https://callback.example.test/refund',
        'token' => 'refund-token',
        'status' => 1,
    ]);
    foreach (['commit', 'sync', 'revalidate', 'cancel'] as $action) {
        Task::factory()->create(['order_id' => $order->id, 'action' => $action, 'status' => 'stopped']);
    }
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('get')->once()->with($order->id)->andReturn([
        'code' => 1,
        'data' => ['status' => 'cancelled', 'vendor_id' => 'cancelled-upstream'],
    ]);
    injectOrderMutationApi($this->orderMutationAction, $api);

    orderMutationSuccess(fn () => $this->orderMutationAction->sync($order->id));

    $refund = Transaction::where('type', 'cancel')->where('transaction_id', $order->id)->sole();
    expect($cert->fresh()->status)->toBe('cancelled')
        ->and($cert->fresh()->vendor_id)->toBe('cancelled-upstream')
        ->and($order->fresh()->cancelled_at->toDateTimeString())->toBe('2026-07-31 14:15:16')
        ->and((string) $user->fresh()->balance)->toBe('123.45')
        ->and((string) $refund->amount)->toBe('123.45')
        ->and($refund->user_id)->toBe($user->id)
        ->and($refund->standard_count)->toBe(-1)
        ->and($refund->wildcard_count)->toBe(0)
        ->and(Task::where('order_id', $order->id)->orderBy('action')->pluck('action')->all())->toBe(['callback']);
});

test('updateDCV 将防抖剩余秒数原样返回错误响应', function () {
    $action = Mockery::mock(Action::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $action->shouldReceive('checkDuplicate')->once()->with('updateDCV', [123])->andReturn(37);

    orderMutationError(
        fn () => $action->updateDCV(123, 'txt'),
        '请在 37 秒后再提交修改',
    );
});

test('updateDCV 防抖键按订单隔离而不会阻塞其他订单', function () {
    Carbon::setTestNow('2026-07-31 12:00:00');
    [$first, $firstCert] = orderMutationFixture('unpaid', [], [
        'alternative_names' => 'first.example.test',
        'csr' => 'unused-csr',
    ]);
    [$second, $secondCert] = orderMutationFixture('unpaid', [], [
        'alternative_names' => 'second.example.test',
        'csr' => 'unused-csr',
    ]);

    orderMutationSuccess(fn () => $this->orderMutationAction->updateDCV($first->id, 'txt'));
    orderMutationSuccess(fn () => $this->orderMutationAction->updateDCV($second->id, 'txt'));

    expect($firstCert->fresh()->dcv)->toBe(['method' => 'txt'])
        ->and($secondCert->fresh()->dcv)->toBe(['method' => 'txt']);
});

test('updateDCV processing 非委托 TXT 精确发送方法且不创建可匹配的委托任务', function () {
    [$order, $cert, , $user] = orderMutationFixture('processing', [], [
        'alternative_names' => 'example.test',
        'csr' => 'unused-csr',
        'dcv' => ['method' => 'file'],
        'validation' => [['domain' => 'example.test', 'method' => 'file', 'content' => 'old']],
    ], ['ca' => 'sectigo']);
    CnameDelegation::factory()->create([
        'user_id' => $user->id,
        'zone' => 'example.test',
        'prefix' => '_pki-validation',
        'valid' => true,
    ]);
    $apiDcv = [
        'method' => 'txt',
        'dns' => ['host' => '_pki-validation.example.test', 'value' => 'new-token'],
    ];
    $apiValidation = [[
        'domain' => 'example.test',
        'host' => '_pki-validation.example.test',
        'value' => 'new-token',
    ]];
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('updateDCV')->once()->with($order->id, 'txt')->andReturn([
        'code' => 1,
        'data' => ['dcv' => $apiDcv, 'validation' => $apiValidation],
    ]);
    injectOrderMutationApi($this->orderMutationAction, $api);

    $response = orderMutationSuccess(fn () => $this->orderMutationAction->updateDCV($order->id, 'txt'));

    expect($response['data'])->toBe([
        'dcv' => $apiDcv,
        'validation' => $apiValidation,
    ])->and($cert->fresh()->dcv)->toBe($apiDcv)
        ->and($cert->fresh()->validation)->toBe([[
            'domain' => 'example.test',
            'host' => '_pki-validation.example.test',
            'value' => 'new-token',
            'method' => 'txt',
        ]])
        ->and(Task::where('order_id', $order->id)->where('action', 'delegation')->exists())->toBeFalse();
});

test('updateDCV processing 委托方法对上游转 txt 并创建委托任务', function () {
    [$order, $cert] = orderMutationFixture('processing', [], [
        'alternative_names' => 'example.test',
        'csr' => 'unused-csr',
    ], ['ca' => 'sectigo']);
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('updateDCV')->once()->with($order->id, 'txt')->andReturn([
        'code' => 1,
        'data' => [
            'dcv' => [
                'method' => 'txt',
                'dns' => ['host' => '_dnsauth.example.test', 'value' => 'delegated-token'],
            ],
        ],
    ]);
    injectOrderMutationApi($this->orderMutationAction, $api);

    orderMutationSuccess(fn () => $this->orderMutationAction->updateDCV($order->id, 'delegation'));

    $fresh = $cert->fresh();
    expect($fresh->dcv['is_delegate'])->toBeTrue()
        ->and($fresh->dcv['ca'])->toBe('sectigo')
        ->and($fresh->validation[0]['is_delegate'])->toBeTrue()
        ->and(Task::where('order_id', $order->id)->where('action', 'delegation')->count())->toBe(1);
});

test('updateDCV 单域 Certum 转委托共用根域绑定并冻结当前代理域', function (string $status) {
    [$order, $cert, , $user] = orderMutationFixture($status, [], [
        'common_name' => 'example.com',
        'alternative_names' => 'example.com,www.example.com',
        'csr' => 'unused-csr',
        'dcv' => ['method' => 'cname'],
        'validation' => [['domain' => 'example.com', 'method' => 'cname', 'value' => 'old.cname.test', 'verified' => 1]],
    ], ['ca' => 'certum', 'total_max' => 1]);
    $oldRoot = CnameDelegation::factory()->create([
        'user_id' => $user->id, 'zone' => 'example.com', 'prefix' => '_certum',
        'proxy_domain' => 'legacy.example.net', 'valid' => true,
    ]);
    $apiDcv = ['method' => 'txt', 'dns' => ['host' => '_certum', 'value' => 'NewToken']];
    $api = Mockery::mock(Api::class);
    if ($status === 'processing') {
        $api->shouldReceive('updateDCV')->once()->with($order->id, 'txt')->andReturn([
            'code' => 1, 'data' => ['dcv' => $apiDcv],
        ]);
    } else {
        $api->shouldNotReceive('updateDCV');
    }
    injectOrderMutationApi($this->orderMutationAction, $api);

    $response = orderMutationSuccess(fn () => $this->orderMutationAction->updateDCV($order->id, 'delegation'));
    $rows = array_column($response['data']['validation'], null, 'domain');
    $this->assertDatabaseMissing('cname_delegations', ['user_id' => $user->id, 'zone' => 'www.example.com', 'prefix' => '_certum']);
    $cert->refresh();
    expect($response['data']['dcv'])->toEqual($status === 'processing' ? $apiDcv : ['method' => 'txt', 'ca' => 'certum', 'is_delegate' => true])
        ->and($response['data']['validation'])->toEqual($cert->validation)
        ->and($cert->dcv['is_delegate'])->toBeTrue()
        ->and(array_keys($rows))->toBe(['example.com', 'www.example.com'])
        ->and($oldRoot->fresh()->proxy_domain)->toBe('legacy.example.net')
        ->and($rows['example.com']['delegation_valid'])->toBeFalse();
    foreach ($rows as $row) {
        expect($row['delegation_id'])->toBe($oldRoot->id)
            ->and($row['delegation_zone'])->toBe($oldRoot->zone)
            ->and($row['delegation_target'])->toBe($oldRoot->label.'.proxy.example.com')
            ->and($row['value'] ?? null)->toBe($status === 'processing' ? 'NewToken' : null)
            ->and($row)->not->toHaveKey('verified');
    }
})->with(['pending', 'processing']);

test('updateDCV 离开委托且上游未返回挑战时清除旧绑定及验证结果', function () {
    [$order, $cert, , $user] = orderMutationFixture('processing', [], [
        'alternative_names' => 'example.com',
        'csr' => 'unused-csr',
        'dcv' => ['method' => 'txt', 'ca' => 'certum', 'is_delegate' => true],
    ], ['ca' => 'certum', 'total_max' => 1]);
    $bound = CnameDelegation::factory()->create([
        'user_id' => $user->id, 'zone' => 'example.com', 'prefix' => '_certum',
    ]);
    $cert->update(['validation' => [[
        'domain' => 'example.com', 'method' => 'txt', 'value' => 'PreviousToken', 'verified' => 1,
        'is_delegate' => true, 'delegation_id' => $bound->id, 'delegation_target' => $bound->target_fqdn,
        'delegation_zone' => $bound->zone, 'auto_txt_written' => true,
    ]]]);
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('updateDCV')->once()->with($order->id, 'cname')->andReturn(['code' => 1]);
    injectOrderMutationApi($this->orderMutationAction, $api);

    $response = orderMutationSuccess(fn () => $this->orderMutationAction->updateDCV($order->id, 'cname'));
    $cert->refresh();
    expect($response['data'])->toEqual([
        'dcv' => ['method' => 'cname'], 'validation' => [['domain' => 'example.com', 'method' => 'cname']],
    ])->and($cert->dcv)->toEqual($response['data']['dcv'])
        ->and($cert->validation)->toEqual($response['data']['validation'])
        ->and($bound->fresh()->target_fqdn)->toBe($bound->target_fqdn)
        ->and(Task::where('order_id', $order->id)->where('action', 'delegation')->exists())->toBeFalse();
});

test('updateDCV 在上游没有挑战时返回由当前 CSR 和订单唯一值生成的 Sectigo CNAME', function (string $status, ?string $uniqueValue) {
    $group = SettingGroup::firstOrCreate(['name' => 'site'], ['title' => 'Site', 'weight' => 1]);
    Setting::updateOrCreate(['group_id' => $group->id, 'key' => 'sectigoDcv'], ['type' => 'boolean', 'value' => true, 'weight' => 0]);
    Setting::clearGroupCache($group->id);
    [$order, $cert] = orderMutationFixture($status, [], [
        'alternative_names' => 'example.com', 'csr' => $this->generateTestCsr(), 'unique_value' => $uniqueValue,
    ], ['ca' => 'sectigo', 'total_max' => 1]);
    $api = Mockery::mock(Api::class);
    if ($status === 'processing') {
        $api->shouldReceive('updateDCV')->once()->with($order->id, 'cname')->andReturn(['code' => 1]);
    } else {
        $api->shouldNotReceive('updateDCV');
    }
    injectOrderMutationApi($this->orderMutationAction, $api);

    $response = orderMutationSuccess(fn () => $this->orderMutationAction->updateDCV($order->id, 'cname'));
    $dns = $response['data']['dcv']['dns'];
    $valueLabel = $uniqueValue === null ? 'cn[0-9]+' : preg_quote(strtolower($uniqueValue), '/');
    expect($dns['type'])->toBe('CNAME')
        ->and($dns['value'])->toMatch('/^[a-f0-9]{32}\.[a-f0-9]{32}\.'.$valueLabel.'\.sectigo\.com$/')
        ->and($response['data']['validation'][0]['value'])->toBe($dns['value'])
        ->and($cert->fresh()->dcv['dns'])->toEqual($dns);
})->with([
    '待提交沿用订单唯一值' => ['pending', 'OrderToken'],
    '待提交缺值自动生成' => ['pending', null],
    '处理中沿用订单唯一值' => ['processing', 'OrderToken'],
    '处理中缺值自动生成' => ['processing', null],
]);

test('updateDCV unpaid 和 pending 都精确写入本地验证数据且不调上游', function (string $status) {
    [$order, $cert] = orderMutationFixture($status, [], [
        'alternative_names' => 'example.test',
        'csr' => 'unused-csr',
    ]);
    $api = Mockery::mock(Api::class);
    $api->shouldNotReceive('updateDCV');
    injectOrderMutationApi($this->orderMutationAction, $api);

    $response = orderMutationSuccess(fn () => $this->orderMutationAction->updateDCV($order->id, 'txt'));

    expect($response['data'])->toBe([
        'dcv' => ['method' => 'txt'],
        'validation' => [['domain' => 'example.test', 'method' => 'txt']],
    ])->and($cert->fresh()->dcv)->toBe(['method' => 'txt'])
        ->and($cert->fresh()->validation)->toBe([['domain' => 'example.test', 'method' => 'txt']]);
})->with(['unpaid', 'pending']);

test('updateDCV 不能跳过通配符与文件验证的兼容性检查', function () {
    [$order, $cert] = orderMutationFixture('unpaid', [], [
        'alternative_names' => '*.example.test',
        'csr' => 'unused-csr',
        'dcv' => null,
        'validation' => null,
    ]);

    orderMutationError(
        fn () => $this->orderMutationAction->updateDCV($order->id, 'file'),
        '通配符域名 *.example.test 不能使用文件验证方法',
    );
    expect($cert->fresh()->dcv)->toBeNull();
});

test('commit 为 SMIME OV 重签精确发送前驱和主体资料并返回完整结果', function () {
    [$order, $cert, $product] = orderMutationFixture('pending', [
        'period' => 24,
        'plus' => 1,
        'contact' => ['email' => 'contact@example.test'],
        'organization' => ['name' => 'Mutation Org', 'country' => 'CN'],
    ], [
        'action' => 'reissue',
        'email' => 'smime@example.test',
        'csr' => 'mutation-csr',
        'dcv' => ['method' => 'delegation', 'is_delegate' => true, 'ca' => 'sectigo'],
        'validation' => [[
            'domain' => 'new.example.test',
            'method' => 'dns',
            'verified' => 1,
            'delegation_id' => 123,
        ]],
    ], [
        'product_type' => Product::TYPE_SMIME,
        'validation_type' => 'ov',
        'api_id' => 'smime-product-code',
        'source' => 'mutation-source',
    ]);
    $lastCert = Cert::factory()->create([
        'order_id' => $order->id,
        'status' => 'reissued',
        'api_id' => 'last-upstream-id',
        'cert' => 'last-certificate',
        'alternative_names' => 'last.example.test',
    ]);
    $cert->update(['last_cert_id' => $lastCert->id]);
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('reissue')->once()->with(Mockery::on(function (array $data) use ($order, $product) {
        expect($data['product_api_id'])->toBe($product->api_id)
            ->and($data['source'])->toBe('mutation-source')
            ->and($data['product_type'])->toBe(Product::TYPE_SMIME)
            ->and($data['period'])->toBe(24)
            ->and($data['plus'])->toBe(1)
            ->and($data['contact'])->toBe($order->contact)
            ->and($data['organization'])->toBe($order->organization)
            ->and($data['email'])->toBe('smime@example.test')
            ->and($data['csr'])->toBe('mutation-csr')
            ->and($data['last_api_id'])->toBe('last-upstream-id')
            ->and($data['last_cert'])->toBe('last-certificate')
            ->and($data['last_alternative_names'])->toBe('last.example.test');

        return true;
    }))->andReturn([
        'code' => 1,
        'data' => [
            'api_id' => 'new-upstream-id',
            'dcv' => ['method' => 'dns'],
            'validation' => [['domain' => 'new.example.test', 'status' => 'pending']],
        ],
    ]);
    injectOrderMutationApi($this->orderMutationAction, $api);

    $response = orderMutationSuccess(fn () => $this->orderMutationAction->commit($order->id));

    $cert->refresh();
    expect($response['data'])->toBe([
        'order_id' => $order->id,
        'cert_apply_status' => 0,
        'dcv' => ['method' => 'dns', 'is_delegate' => true, 'ca' => 'sectigo'],
        'validation' => [
            [
                'domain' => 'new.example.test',
                'status' => 'pending',
                'method' => 'dns',
                'verified' => 1,
                'delegation_id' => 123,
            ],
        ],
    ])->and($cert->api_id)->toBe('new-upstream-id')
        ->and($cert->cert_apply_status)->toBe(0)
        ->and($cert->status)->toBe('processing');
});

test('commit 为 SSL DV 新单不会泄露 SMIME 组织或前驱字段', function () {
    [$order] = orderMutationFixture('pending', [
        'contact' => ['email' => 'contact@example.test'],
        'organization' => ['name' => 'Should Not Be Sent'],
    ], [
        'action' => 'new',
        'email' => 'should-not-send@example.test',
        'amount' => '1.00',
    ]);
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('new')->once()->with(Mockery::on(function (array $data) {
        expect($data['email'])->toBe('should-not-send@example.test')
            ->and(array_key_exists('organization', $data))->toBeFalse()
            ->and(array_key_exists('last_api_id', $data))->toBeFalse()
            ->and(array_key_exists('last_cert', $data))->toBeFalse()
            ->and(array_key_exists('last_alternative_names', $data))->toBeFalse();

        return true;
    }))->andReturn(['code' => 1, 'data' => ['api_id' => 'ssl-upstream-id']]);
    injectOrderMutationApi($this->orderMutationAction, $api);

    $response = orderMutationSuccess(fn () => $this->orderMutationAction->commit($order->id));

    expect($response['data'])->toBe([
        'order_id' => $order->id,
        'cert_apply_status' => 0,
        'dcv' => [['domain' => 'example.com', 'method' => 'txt']],
        'validation' => [],
    ]);
});

test('commit 单域 Certum 只收到 www 挑战时返回本地补齐的根域绑定', function () {
    [$order, $cert] = orderMutationFixture('pending', [], [
        'action' => 'new', 'amount' => '1.00', 'common_name' => 'example.com', 'alternative_names' => 'example.com,www.example.com',
        'dcv' => ['method' => 'txt', 'ca' => 'certum', 'is_delegate' => true], 'validation' => [],
    ], ['ca' => 'certum', 'total_max' => 1]);
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('new')->once()->andReturn(['code' => 1, 'data' => [
        'api_id' => 'new-id', 'cert_apply_status' => 1,
        'validation' => [['domain' => 'www.example.com', 'method' => 'txt', 'host' => '_certum', 'value' => 'SharedToken']],
    ]]);
    injectOrderMutationApi($this->orderMutationAction, $api);

    $response = orderMutationSuccess(fn () => $this->orderMutationAction->commit($order->id));
    $cert->refresh();
    $rows = array_column($response['data']['validation'], null, 'domain');
    expect($response['data']['order_id'])->toBe($order->id)
        ->and($response['data']['cert_apply_status'])->toBe(1)
        ->and($cert->cert_apply_status)->toBe(1)
        ->and($response['data']['dcv'])->toEqual(['method' => 'txt', 'ca' => 'certum', 'is_delegate' => true])
        ->and($response['data']['validation'])->toEqual($cert->validation)
        ->and($rows)->toHaveCount(2)
        ->and($rows['www.example.com']['value'])->toBe('SharedToken')
        ->and($rows['example.com']['value'])->toBe('SharedToken')
        ->and($rows['www.example.com']['delegation_id'])->toBe($rows['example.com']['delegation_id']);
    $bound = CnameDelegation::where('user_id', $order->user_id)->where('prefix', '_certum')->sole();
    expect($bound->zone)->toBe('example.com');
    foreach ($rows as $row) {
        expect($row['delegation_id'])->toBe($bound->id)
            ->and($row['delegation_target'])->toBe($bound->target_fqdn);
    }
});

test('commit 上游失败精确保留消息和结构化错误', function () {
    [$order, $cert] = orderMutationFixture('pending', [], [
        'action' => 'new',
        'amount' => '1.00',
    ]);
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('new')->once()->andReturn([
        'code' => 0,
        'msg' => '上游拒绝提交',
        'errors' => ['domain' => ['域名未通过校验']],
    ]);
    injectOrderMutationApi($this->orderMutationAction, $api);

    $response = orderMutationError(
        fn () => $this->orderMutationAction->commit($order->id),
        '上游拒绝提交',
    );

    expect($response['errors'])->toBe(['domain' => ['域名未通过校验']])
        ->and($cert->fresh()->status)->toBe('pending');
});

test('pay 批量上限使用严格大于语义', function () {
    config()->set('batch.max_upstream', 1);

    orderMutationError(
        fn () => $this->orderMutationAction->pay([PHP_INT_MAX], false),
        '订单或相关数据不存在',
    );
    orderMutationError(
        fn () => $this->orderMutationAction->pay([PHP_INT_MAX - 1, PHP_INT_MAX], false),
        '订单数量不能超过1',
    );
});

test('archive 不受旧手工已续的三十天窗口限制', function (int $days) {
    Carbon::setTestNow('2026-07-31 12:00:00');
    [$order, $cert] = orderMutationFixture('active', [
        'period_till' => now()->addDays($days),
    ]);
    orderMutationSuccess(fn () => $this->orderMutationAction->archive($order->id));
    expect($cert->fresh()->status)->toBe('archived');
})->with([30, 200]);

test('cancel 退款期在精确边界内允许而早一秒拒绝', function (bool $insideWindow) {
    Carbon::setTestNow('2026-07-31 12:00:00');
    [$order, $cert, $product, $user] = orderMutationFixture('cancelling', [], [
        'amount' => '123.45',
        'action' => 'new',
    ], [
        'refund_period' => 30,
    ]);
    Transaction::create([
        'user_id' => $user->id,
        'type' => 'order',
        'transaction_id' => $order->id,
        'amount' => '-123.45',
        'standard_count' => 1,
        'wildcard_count' => 0,
    ]);
    $api = Mockery::mock(Api::class);
    if ($insideWindow) {
        $api->shouldReceive('cancel')->once()->with($order->id)->andReturn(['code' => 1]);
    } else {
        $api->shouldNotReceive('cancel');
    }
    injectOrderMutationApi($this->orderMutationAction, $api);
    Order::where('id', $order->id)->update([
        'created_at' => now()->subDays(30)->subSecond($insideWindow ? 0 : 1),
    ]);

    if ($insideWindow) {
        orderMutationSuccess(fn () => $this->orderMutationAction->cancel($order->id));
        expect($cert->fresh()->status)->toBe('cancelled')
            ->and(Transaction::where('type', 'cancel')->where('transaction_id', $order->id)->count())->toBe(1)
            ->and((string) $user->fresh()->balance)->toBe('0.00');
    } else {
        orderMutationError(
            fn () => $this->orderMutationAction->cancel($order->id),
            '订单已超过'.$product->refund_period.'天',
        );
        expect($cert->fresh()->status)->toBe('cancelling')
            ->and(Transaction::where('type', 'cancel')->where('transaction_id', $order->id)->exists())->toBeFalse();
    }
})->with([
    'exact boundary' => [true],
    'one second outside' => [false],
]);

test('commitCancel 退款期在精确边界内创建取消任务而早一秒拒绝', function (bool $insideWindow) {
    Carbon::setTestNow('2026-07-31 12:00:00');
    [$order, $cert, $product] = orderMutationFixture('active', [], [], [
        'refund_period' => 30,
    ]);
    Order::where('id', $order->id)->update([
        'created_at' => now()->subDays(30)->subSecond($insideWindow ? 0 : 1),
    ]);

    if ($insideWindow) {
        orderMutationSuccess(fn () => $this->orderMutationAction->commitCancel($order->id));
        expect($cert->fresh()->status)->toBe('cancelling')
            ->and(Task::where('order_id', $order->id)->where('action', 'cancel')->sole()->status)->toBe('executing');
    } else {
        orderMutationError(
            fn () => $this->orderMutationAction->commitCancel($order->id),
            '订单已超过 '.$product->refund_period.' 天不能取消',
        );
        expect($cert->fresh()->status)->toBe('active')
            ->and(Task::where('order_id', $order->id)->exists())->toBeFalse();
    }
})->with([
    'exact boundary' => [true],
    'one second outside' => [false],
]);

test('人工触发 revalidate 强制清除已写标记并兼容大写 TXT 方法重新派发委托写入任务', function () {
    [$order, $cert, , $user] = orderMutationFixture('processing', [], [
        'alternative_names' => 'example.com',
        'dcv' => ['method' => 'TXT', 'is_delegate' => true, 'ca' => 'sectigo'],
    ], ['ca' => 'sectigo', 'total_max' => 1]);
    $delegation = CnameDelegation::factory()->create([
        'user_id' => $user->id,
        'zone' => 'example.com',
        'prefix' => '_pki-validation',
        'proxy_domain' => 'proxy.example.com',
        'valid' => true,
    ]);
    $cert->update(['validation' => [[
        'domain' => 'example.com',
        'method' => 'TXT',
        'host' => '_pki-validation',
        'value' => 'CurrentToken',
        'is_delegate' => true,
        'delegation_id' => $delegation->id,
        'delegation_zone' => 'example.com',
        'delegation_target' => $delegation->target_fqdn,
        'auto_txt_written' => true,
        'auto_txt_written_at' => '2026-01-01 00:00:00',
    ]]]);
    DomainValidationRecord::create([
        'order_id' => $order->id,
        'last_check_at' => now()->subHour(),
        'next_check_at' => now()->addHours(6),
    ]);
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('revalidate')->twice()->with($order->id)->andReturn(['code' => 1]);
    injectOrderMutationApi($this->orderMutationAction, $api);

    // 默认后台任务调用（如 ValidateCommand -> TaskJob）：保留已写标记与退避记录，不重复派发 delegation
    orderMutationSuccess(fn () => $this->orderMutationAction->revalidate($order->id));
    expect(DomainValidationRecord::where('order_id', $order->id)->exists())->toBeTrue()
        ->and($cert->fresh()->validation[0]['auto_txt_written'])->toBeTrue()
        ->and(Task::where('order_id', $order->id)->orderBy('action')->pluck('action')->all())->toBe(['sync']);

    // 人工点击验证（forceRewriteTxt=true）：通过校验后重置退避并清除已写标记，强制派发 delegation
    Cache::store('runtime')->flush();
    Task::where('order_id', $order->id)->delete();
    orderMutationSuccess(fn () => $this->orderMutationAction->revalidate($order->id, true));

    expect(DomainValidationRecord::where('order_id', $order->id)->exists())->toBeFalse()
        ->and($cert->fresh()->validation[0])->not->toHaveKey('auto_txt_written')
        ->and(Task::where('order_id', $order->id)->orderBy('action')->pluck('action')->all())->toBe(['delegation', 'sync']);
});

test('sync 在待验证挑战轮换时重置验证退避记录，状态变更或挑战未变时不误删', function () {
    [$order, $cert] = orderMutationFixture('processing', [], [
        'alternative_names' => 'example.com',
        'dcv' => ['method' => 'txt'],
        'validation' => [['domain' => 'example.com', 'method' => 'txt', 'host' => '_dnsauth', 'value' => 'OldToken']],
    ]);
    DomainValidationRecord::create([
        'order_id' => $order->id,
        'last_check_at' => now()->subHour(),
        'next_check_at' => now()->addHours(12),
    ]);
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('get')->twice()->with($order->id)->andReturn(
        ['code' => 1, 'data' => [
            'status' => 'processing',
            'dcv' => ['method' => 'txt'],
            'validation' => [['domain' => 'example.com', 'method' => 'txt', 'host' => '_dnsauth', 'value' => 'OldToken']],
        ]],
        ['code' => 1, 'data' => [
            'status' => 'processing',
            'dcv' => ['method' => 'txt'],
            'validation' => [['domain' => 'example.com', 'method' => 'txt', 'host' => '_dnsauth', 'value' => 'RotatedToken']],
        ]],
    );
    injectOrderMutationApi($this->orderMutationAction, $api);

    $this->orderMutationAction->sync($order->id, true);
    expect(DomainValidationRecord::where('order_id', $order->id)->exists())->toBeTrue();

    Cache::store('runtime')->flush();
    $this->orderMutationAction->sync($order->id, true);
    expect(DomainValidationRecord::where('order_id', $order->id)->exists())->toBeFalse()
        ->and($cert->fresh()->validation[0]['value'])->toBe('RotatedToken');

    // 状态同步跃迁（processing -> active）或非 processing 状态时不走退避重置分支
    [$issuedOrder] = orderMutationFixture('processing', [], [
        'alternative_names' => 'example.com',
        'dcv' => ['method' => 'txt'],
        'validation' => [['domain' => 'example.com', 'method' => 'txt', 'host' => '_dnsauth', 'value' => 'Old']],
    ]);
    [$approvingOrder] = orderMutationFixture('approving', [], [
        'alternative_names' => 'example.com',
        'dcv' => ['method' => 'txt'],
        'validation' => [['domain' => 'example.com', 'method' => 'txt', 'host' => '_dnsauth', 'value' => 'Old']],
    ]);
    DomainValidationRecord::create(['order_id' => $issuedOrder->id, 'last_check_at' => now(), 'next_check_at' => now()->addHour()]);
    DomainValidationRecord::create(['order_id' => $approvingOrder->id, 'last_check_at' => now(), 'next_check_at' => now()->addHour()]);

    $guardApi = Mockery::mock(Api::class);
    $guardApi->shouldReceive('get')->once()->with($issuedOrder->id)->andReturn([
        'code' => 1,
        'data' => [
            'status' => 'active',
            'dcv' => ['method' => 'txt'],
            'validation' => [['domain' => 'example.com', 'method' => 'txt', 'host' => '_dnsauth', 'value' => 'Changed']],
        ],
    ]);
    $guardApi->shouldReceive('get')->once()->with($approvingOrder->id)->andReturn([
        'code' => 1,
        'data' => [
            'status' => 'approving',
            'dcv' => ['method' => 'txt'],
            'validation' => [['domain' => 'example.com', 'method' => 'txt', 'host' => '_dnsauth', 'value' => 'Changed']],
        ],
    ]);
    injectOrderMutationApi($this->orderMutationAction, $guardApi);

    $this->orderMutationAction->sync($issuedOrder->id, true);
    $this->orderMutationAction->sync($approvingOrder->id, true);
    expect(DomainValidationRecord::where('order_id', $issuedOrder->id)->exists())->toBeTrue()
        ->and(DomainValidationRecord::where('order_id', $approvingOrder->id)->exists())->toBeTrue();
});

test('单域名 Sectigo www 本地 CNAME 生成根域 host，且默认代理域缺失时返回统一业务错误', function () {
    $group = SettingGroup::firstOrCreate(['name' => 'site'], ['title' => 'Site', 'weight' => 1]);
    Setting::updateOrCreate(['group_id' => $group->id, 'key' => 'sectigoDcv'], ['type' => 'boolean', 'value' => true, 'weight' => 0]);
    Setting::clearGroupCache($group->id);
    [$order] = orderMutationFixture('pending', [], [
        'alternative_names' => 'www.example.com',
        'csr' => $this->generateTestCsr(),
        'unique_value' => 'OrderToken',
    ], ['ca' => 'sectigo', 'total_max' => 1]);

    DomainValidationRecord::create(['order_id' => $order->id, 'last_check_at' => now(), 'next_check_at' => now()->addHour()]);
    $response = orderMutationSuccess(fn () => $this->orderMutationAction->updateDCV($order->id, 'cname'));
    expect($response['data']['validation'][0]['host'])->toBe($response['data']['dcv']['dns']['host'])
        ->and(DomainValidationRecord::where('order_id', $order->id)->exists())->toBeFalse();

    DomainValidationRecord::create(['order_id' => $order->id, 'last_check_at' => now(), 'next_check_at' => now()->addHour()]);
    Cache::store('runtime')->flush();
    Setting::setValue('delegation', 'delegationDomain', '');
    orderMutationError(
        fn () => $this->orderMutationAction->updateDCV($order->id, 'delegation'),
        '默认委托代理域未配置或配置无效',
    );
    expect(DomainValidationRecord::where('order_id', $order->id)->exists())->toBeTrue();
});

test('revalidate 防抖精确返回剩余秒数且按订单隔离', function () {
    $partial = Mockery::mock(Action::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $partial->shouldReceive('checkDuplicate')->once()->with('revalidate', [456])->andReturn(42);
    orderMutationError(
        fn () => $partial->revalidate(456),
        '请在 42 秒后再提交验证',
    );

    Queue::fake();
    Carbon::setTestNow('2026-07-31 12:00:00');
    [$first] = orderMutationFixture('processing', [], ['dcv' => ['method' => 'admin'], 'validation' => []]);
    [$second] = orderMutationFixture('processing', [], ['dcv' => [], 'validation' => []]);
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('revalidate')->once()->with($first->id)->andReturn(['code' => 1]);
    $api->shouldReceive('revalidate')->once()->with($second->id)->andReturn(['code' => 1]);
    injectOrderMutationApi($this->orderMutationAction, $api);

    orderMutationSuccess(fn () => $this->orderMutationAction->revalidate($first->id));
    orderMutationSuccess(fn () => $this->orderMutationAction->revalidate($second->id));

    $syncTask = Task::where('order_id', $first->id)->where('action', 'sync')->sole();
    expect($syncTask->started_at->toDateTimeString())->toBe('2026-07-31 12:00:30')
        ->and(Task::where('order_id', $first->id)->pluck('action')->all())->toBe(['sync'])
        ->and(Task::where('order_id', $second->id)->pluck('action')->all())->toBe(['sync']);
});

test('revalidate 对需要挑战内容的方法逐项校验就绪状态，且非委托 TXT 或非 TXT 委托不创建委托任务', function (string $method) {
    Queue::fake();
    [$order] = orderMutationFixture('processing', [], [
        'alternative_names' => 'example.com',
        'dcv' => ['method' => $method],
        'validation' => [['domain' => 'example.com', 'method' => $method]],
    ]);
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('get')->once()->with($order->id)->andReturn([
        'code' => 1,
        'data' => [
            'status' => 'processing',
            'dcv' => ['method' => $method],
            'validation' => [['domain' => 'example.com', 'method' => $method]],
        ],
    ]);
    injectOrderMutationApi($this->orderMutationAction, $api);

    orderMutationError(
        fn () => $this->orderMutationAction->revalidate($order->id),
        '验证记录同步中，请稍后再试',
    );
})->with(['txt', 'cname', 'file', 'http', 'https']);

test('revalidate 非委托 TXT 与 CNAME 伪造委托标记均不派发 delegation 任务', function (array $dcv, array $row) {
    Queue::fake();
    [$order] = orderMutationFixture('processing', [], [
        'alternative_names' => 'example.com',
        'dcv' => $dcv,
        'validation' => [$row],
    ]);
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('revalidate')->once()->with($order->id)->andReturn(['code' => 1]);
    injectOrderMutationApi($this->orderMutationAction, $api);

    orderMutationSuccess(fn () => $this->orderMutationAction->revalidate($order->id));
    expect(Task::where('order_id', $order->id)->pluck('action')->all())->toBe(['sync']);
})->with([
    'plain txt' => [['method' => 'txt'], ['domain' => 'example.com', 'method' => 'txt', 'host' => '_dnsauth', 'value' => 'Tok']],
    'cname with delegate flag' => [['method' => 'cname', 'is_delegate' => true], ['domain' => 'example.com', 'method' => 'cname', 'host' => '_dnsauth', 'value' => 'target.test']],
]);

test('orderValidation 在 auto 与 deploy 渠道沿用根域原代理域，手工渠道使用当前默认代理域', function (string $channel, string $expectedProxy) {
    $this->configureTestDelegationProxyDomain('legacy.proxy.test');
    $this->configureTestDelegationProxyDomain('proxy.example.com');

    [$order, $cert, , $user] = orderMutationFixture('processing', [], [
        'channel' => $channel,
        'alternative_names' => 'sub.example.com',
        'dcv' => ['method' => 'txt', 'ca' => 'sectigo', 'is_delegate' => true],
        'validation' => [],
    ], ['ca' => 'sectigo', 'total_max' => 1]);
    CnameDelegation::factory()->create([
        'user_id' => $user->id,
        'zone' => 'example.com',
        'prefix' => '_pki-validation',
        'proxy_domain' => 'legacy.proxy.test',
        'valid' => false,
    ]);

    $api = Mockery::mock(Api::class);
    $api->shouldReceive('get')->once()->with($order->id)->andReturn([
        'code' => 1,
        'data' => [
            'status' => 'processing',
            'dcv' => ['method' => 'txt', 'dns' => ['host' => '_pki-validation', 'value' => 'Tok']],
            'validation' => [['domain' => 'sub.example.com', 'method' => 'txt', 'value' => 'Tok']],
        ],
    ]);
    injectOrderMutationApi($this->orderMutationAction, $api);

    $this->orderMutationAction->sync($order->id, true);
    expect($cert->fresh()->validation[0]['delegation_target'])->toEndWith('.'.$expectedProxy);
})->with([
    'auto' => ['auto', 'legacy.proxy.test'],
    'deploy' => ['deploy', 'legacy.proxy.test'],
    'web' => ['web', 'proxy.example.com'],
]);

test('updateDCV processing 单域名与多域名 www 共用根域验证规则', function (int|string $totalMax) {
    $group = SettingGroup::firstOrCreate(['name' => 'site'], ['title' => 'Site', 'weight' => 1]);
    Setting::updateOrCreate(['group_id' => $group->id, 'key' => 'sectigoDcv'], ['type' => 'boolean', 'value' => true, 'weight' => 0]);
    Setting::clearGroupCache($group->id);

    [$order, , $product] = orderMutationFixture('processing', [], [
        'alternative_names' => 'www.example.com',
        'csr' => $this->generateTestCsr(),
        'unique_value' => 'OrderToken',
    ], ['ca' => 'sectigo', 'total_max' => (int) $totalMax]);
    if (is_string($totalMax)) {
        $product->setRawAttributes(array_merge($product->getAttributes(), ['total_max' => $totalMax]));
    }

    $api = Mockery::mock(Api::class);
    $api->shouldReceive('updateDCV')->once()->with($order->id, 'cname')->andReturn(['code' => 1, 'data' => []]);
    injectOrderMutationApi($this->orderMutationAction, $api);

    $response = orderMutationSuccess(fn () => $this->orderMutationAction->updateDCV($order->id, 'cname'));
    $prefix = $response['data']['dcv']['dns']['host'];
    expect($response['data']['validation'][0]['host'])->toBe($prefix);
})->with([
    'single int' => [1],
    'single string' => ['1'],
    'multi two' => [2],
    'zero max' => [0],
]);

test('updateDCV 直接验证统一上游子域主机，返回与入库一致', function (string $method, string $host) {
    [$order, $cert] = orderMutationFixture('processing', [], [
        'alternative_names' => 'shop.example.co.uk',
        'csr' => 'unused-csr',
    ], ['ca' => 'digicert', 'total_max' => 5]);
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('updateDCV')->once()->with($order->id, $method)->andReturn([
        'code' => 1, 'data' => [
            'dcv' => ['method' => $method],
            'validation' => [['domain' => 'shop.example.co.uk', 'host' => $host, 'value' => 'target.test']],
        ],
    ]);
    injectOrderMutationApi($this->orderMutationAction, $api);

    $response = orderMutationSuccess(fn () => $this->orderMutationAction->updateDCV($order->id, $method));
    expect($response['data']['validation'][0]['host'])->toBe('_token')
        ->and($cert->fresh()->validation[0]['host'])->toBe('_token');
})->with([['txt', '_token.shop'], ['cname', '_token.shop.example.co.uk.']]);

test('sync 逐域 DNS 方法缺少订单级方法时仍从唯一通配符别名恢复原 SAN', function () {
    [$order, $cert] = orderMutationFixture('processing', [], [
        'alternative_names' => '*.api.example.com', 'dcv' => null, 'validation' => null,
    ], ['ca' => 'digicert']);
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('get')->once()->with($order->id)->andReturn(['code' => 1, 'data' => [
        'status' => 'processing',
        'validation' => [[
            'domain' => 'api.example.com', 'method' => 'CNAME',
            'host' => '_token.api', 'value' => 'target.example.net',
        ]],
    ]]);
    injectOrderMutationApi($this->orderMutationAction, $api);

    $this->orderMutationAction->sync($order->id, true);
    expect($cert->fresh()->validation)->toBe([[
        'domain' => '*.api.example.com', 'method' => 'CNAME',
        'host' => '_token', 'value' => 'target.example.net',
    ]]);
});

test('sync 委托主机从首次返回就不匹配时不补绑也不生成其他 SAN 的空挑战', function () {
    [$order, $cert, , $user] = orderMutationFixture('processing', [], [
        'alternative_names' => 'api.example.com,other.example.com',
        'dcv' => ['method' => 'txt', 'is_delegate' => true, 'ca' => 'digicert'],
        'validation' => [],
    ], ['ca' => 'digicert', 'total_max' => 2]);
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('get')->once()->with($order->id)->andReturn(['code' => 1, 'data' => [
        'status' => 'processing', 'dcv' => ['method' => 'TXT'],
        'validation' => [['domain' => 'api.example.com', 'host' => '_dnsauth.other', 'value' => 'WrongOwner']],
    ]]);
    injectOrderMutationApi($this->orderMutationAction, $api);

    $this->orderMutationAction->sync($order->id, true);
    $rows = $cert->fresh()->validation;
    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray(['domain' => 'api.example.com', 'is_delegate' => false, 'host' => '_dnsauth.other'])
        ->and($rows[0])->not->toHaveKey('delegation_id')
        ->and(CnameDelegation::where('user_id', $user->id)->exists())->toBeFalse();
});

test('updateDCV 跳过缺失主机和非 DNS 行后继续处理独立的大写 CNAME 行', function () {
    [$order, $cert] = orderMutationFixture('processing', [], [
        'alternative_names' => 'a.example.com,b.example.com,c.example.com,d.example.com', 'csr' => 'unused-csr',
    ], ['ca' => 'digicert', 'total_max' => 4]);
    $rows = [
        ['domain' => 'a.example.com', 'method' => 'txt'],
        ['domain' => 'b.example.com', 'method' => 'http', 'host' => '_check.b'],
        ['domain' => 'c.example.com', 'method' => 'CNAME', 'host' => '_hash.c', 'value' => 'target.test'],
        ['domain' => 'd.example.com', 'method' => 'txt', 'host' => '_other.invalid.', 'value' => 'Token'],
    ];
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('updateDCV')->once()->with($order->id, 'txt')->andReturn([
        'code' => 1, 'data' => ['dcv' => ['method' => 'txt'], 'validation' => $rows],
    ]);
    injectOrderMutationApi($this->orderMutationAction, $api);

    $response = orderMutationSuccess(fn () => $this->orderMutationAction->updateDCV($order->id, 'txt'));
    $rows[2]['host'] = '_hash';
    expect($response['data']['validation'])->toBe($rows)
        ->and($cert->fresh()->validation)->toBe($rows);
});

test('revalidate 缺失挑战时按同步后的最新方法判断就绪状态', function () {
    [$order, $cert] = orderMutationFixture('processing', [], [
        'alternative_names' => 'api.example.com', 'dcv' => ['method' => 'TXT'],
        'validation' => [['domain' => 'api.example.com', 'method' => 'txt']],
    ]);
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('get')->once()->with($order->id)->andReturn(['code' => 1, 'data' => [
        'status' => 'processing', 'dcv' => ['method' => 'HTTP'],
        'validation' => [['domain' => 'api.example.com', 'method' => 'http', 'content' => 'NewChallenge']],
    ]]);
    $api->shouldReceive('revalidate')->once()->with($order->id)->andReturn(['code' => 1]);
    injectOrderMutationApi($this->orderMutationAction, $api);

    orderMutationSuccess(fn () => $this->orderMutationAction->revalidate($order->id));
    expect($cert->fresh()->dcv['method'])->toBe('HTTP')
        ->and(Task::where('order_id', $order->id)->pluck('action')->all())->toBe(['sync']);
});

test('sync 拒绝尚未提交的订单且不请求上游挑战', function (string $status, string $message) {
    [$order] = orderMutationFixture($status);
    $api = Mockery::mock(Api::class);
    $api->shouldNotReceive('get');
    injectOrderMutationApi($this->orderMutationAction, $api);

    orderMutationError(fn () => $this->orderMutationAction->sync($order->id, true), $message);
})->with([['pending', '订单未提交'], ['unpaid', '订单未支付']]);
