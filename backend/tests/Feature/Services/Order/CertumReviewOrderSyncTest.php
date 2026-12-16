<?php

use App\Jobs\PullCertumReviewEvents;
use App\Models\Transaction;
use App\Services\Order\Action;
use App\Services\Order\Api\Api;
use App\Services\Order\Document\ReviewSource;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\Traits\CreatesTestData;

uses(CreatesTestData::class);

test('订单同步仅在匹配的 Certum v1 能力上派发审核拉取，覆盖退款提前出口', function (array $case, bool $expected) {
    Cache::put('setting:group_name:ca', ['url' => 'https://upstream.example/api/v2', 'token' => 'fixture-test-token'], 60);
    Cache::put('setting:group_name:site', ['autoRefundOnSync' => true], 60);
    Queue::fake();

    $user = $this->createTestUser();
    $product = $this->createTestProduct(['ca' => $case['ca'] ?? 'Certum', 'source' => 'default', 'validation_type' => $case['validation_type'] ?? 'ov']);
    $order = $this->createTestOrder($user, $product);
    $apiId = $case['api_id'] ?? '82';
    $cert = $this->createTestCert($order, ['api_id' => $apiId, 'status' => 'processing']);
    $status = $case['status'] ?? 'processing';
    if ($status === 'cancelled') {
        Transaction::create([
            'user_id' => $user->id, 'type' => 'order', 'transaction_id' => $order->id,
            'amount' => '-100.00', 'standard_count' => 1, 'wildcard_count' => 0,
        ]);
    }

    $data = ['status' => $status, 'review_note' => '现有审核意见'];
    if (! ($case['old'] ?? false)) {
        $data['review_events_v1'] = ['version' => $case['version'] ?? 1, 'path' => $case['path'] ?? '/api/v2/review-events'];
    }
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('get')->once()->with($order->id)->andReturn(['code' => 1, 'data' => $data]);
    $this->instance(Api::class, $api);

    app(Action::class)->sync($order->id, true, true);

    expect($cert->fresh()->status)->toBe($status)
        ->and($order->fresh()->review_note)->toBe('现有审核意见');
    if ($expected) {
        Queue::assertPushed(PullCertumReviewEvents::class, 1);
        Queue::assertPushed(PullCertumReviewEvents::class, fn ($job) => $job->orderId === $order->id
            && $job->upstreamOrderId === (int) $apiId && $job->confirmedSource === ReviewSource::identity()
            && $job->queue === config('queue.names.tasks') && $job->afterCommit === true);
    } else {
        Queue::assertNotPushed(PullCertumReviewEvents::class);
    }
})->with([
    '普通同步' => [[], true],
    '退款提前出口' => [['status' => 'cancelled'], true],
    '退款出口无上游审核能力' => [['status' => 'cancelled', 'old' => true], false],
    '旧上游' => [['old' => true], false],
    'Certum DV 不查询' => [['validation_type' => 'dv'], false],
    '其它 CA' => [['ca' => 'Other'], false],
    '版本号不匹配' => [['version' => 2], false],
    '路径不匹配' => [['path' => '/different'], false],
    '上游订单号无效' => [['api_id' => '0'], false],
    '最小合法上游订单号' => [['api_id' => '1'], true],
]);
