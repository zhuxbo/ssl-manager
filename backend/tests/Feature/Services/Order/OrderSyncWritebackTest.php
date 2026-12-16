<?php

use App\Models\Product;
use App\Models\Task;
use App\Services\Notification\NotificationCenter;
use App\Services\Order\Action;
use App\Services\Order\Api\Api;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\Traits\CreatesTestData;

uses(CreatesTestData::class);

test('订单同步未收到逐域验证记录时按最新 SAN 补齐挑战', function () {
    $order = $this->createTestOrder($this->createTestUser(), $this->createTestProduct());
    $cert = $this->createTestCert($order, [
        'status' => 'processing',
        'validation' => [['domain' => 'old.example.com', 'method' => 'txt', 'value' => 'old-challenge']],
    ]);
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('get')->once()->with($order->id)->andReturn([
        'code' => 1,
        'data' => [
            'status' => 'processing',
            'alternative_names' => 'new.example.com,*.example.net,',
            'dcv' => ['method' => 'txt', 'dns' => ['host' => '_dnsauth', 'value' => 'new-challenge']],
        ],
    ]);
    $this->instance(Api::class, $api);

    app(Action::class)->sync($order->id, true, true);

    $validation = $cert->fresh()->validation;
    expect(array_column($validation, 'domain'))->toBe(['new.example.com', '*.example.net'])
        ->and(array_column($validation, 'value'))->toBe(['new-challenge', 'new-challenge']);
});

test('同步证书的订购周期只给 SSL 增加赠送天数', function (string $productType, int $expectedDays) {
    $product = $this->createTestProduct(['product_type' => $productType]);
    $order = $this->createTestOrder($this->createTestUser(), $product, [
        'period_from' => null, 'period_till' => null, 'period' => 12, 'plus' => 1,
    ]);
    $this->createTestCert($order, ['status' => 'processing']);
    $issued = Carbon::parse('2026-01-10 00:00:00');
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('get')->once()->with($order->id)->andReturn([
        'code' => 1,
        'data' => [
            'status' => 'active',
            'issued_at' => $issued->timestamp,
            'expires_at' => $issued->copy()->addDays(90)->timestamp,
        ],
    ]);
    $this->instance(Api::class, $api);
    Queue::fake();

    app(Action::class)->sync($order->id, true, true);

    $synced = $order->fresh();
    expect($synced->period_from->timestamp)->toBe($issued->timestamp)
        ->and($synced->period_till->timestamp)->toBe($issued->copy()->addDays($expectedDays)->subSecond()->timestamp);
})->with([
    'SSL' => [Product::TYPE_SSL, 395],
    '代码签名' => [Product::TYPE_CODESIGN, 365],
]);

test('同步待审核订单保留在途任务，同步取消才清理且全程不发签发通知', function () {
    Cache::put('setting:group_name:site', ['autoRefundOnSync' => false], 60);
    Queue::fake();
    $notifications = Mockery::spy(NotificationCenter::class);
    $this->instance(NotificationCenter::class, $notifications);
    $order = $this->createTestOrder($this->createTestUser(), $this->createTestProduct());
    $cert = $this->createTestCert($order, ['status' => 'processing']);
    $task = Task::create(['order_id' => $order->id, 'action' => 'sync', 'status' => 'executing']);

    $api = Mockery::mock(Api::class);
    $api->shouldReceive('get')->twice()->with($order->id)->andReturn(
        ['code' => 1, 'data' => ['status' => 'approving']],
        ['code' => 1, 'data' => ['status' => 'cancelled']],
    );
    $this->instance(Api::class, $api);

    $action = app(Action::class);
    $action->sync($order->id, true, true);
    expect($cert->fresh()->status)->toBe('approving')
        ->and(Task::whereKey($task->id)->exists())->toBeTrue();

    Cache::store('runtime')->flush();
    $action->sync($order->id, true, true);
    expect($cert->fresh()->status)->toBe('cancelled')
        ->and(Task::whereKey($task->id)->exists())->toBeFalse();
    $notifications->shouldNotHaveReceived('dispatch', [Mockery::on(fn ($intent) => $intent->code === 'cert_issued')]);
});
