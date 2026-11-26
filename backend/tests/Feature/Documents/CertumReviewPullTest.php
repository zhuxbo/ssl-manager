<?php

namespace Tests\Feature\Documents;

use App\Services\Order\Document\ReviewPull;
use App\Services\Order\Document\ReviewState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;
use Tests\Traits\CreatesTestData;

class CertumReviewPullTest extends TestCase
{
    use CreatesTestData, RefreshDatabase;

    public function test_late_rejection_keeps_its_original_application_after_rollback(): void
    {
        config(['certum-review.enabled' => true]);
        $this->setReviewUpstream();
        $order = $this->createTestOrder($this->createTestUser(), $this->createTestProduct(['ca' => 'Certum', 'source' => 'default']));
        $previous = $this->createTestCert($order, ['api_id' => '82', 'status' => 'active']);
        $rejected = $this->createTestCert($order, ['api_id' => '82', 'status' => 'cancelled', 'last_cert_id' => $previous->id]);
        $order->update(['latest_cert_id' => $previous->id]);
        $event = self::event($rejected->refer_id);
        Queue::fake();
        Http::fake([
            '*/get?*' => Http::response(['code' => 1, 'data' => ['review_events_v1' => ReviewState::CAPABILITY]]),
            '*/review-events?*' => Http::response(['code' => 1, 'data' => ['through' => 1, 'next_after' => 1, 'has_more' => false, 'items' => [$event]]]),
        ]);
        app(ReviewPull::class)->page($order->id, 82);
        $this->assertDatabaseHas('certum_review_inbox', ['event_id' => $event['event_id'], 'local_cert_id' => $rejected->id, 'order_seq' => 1]);
        $this->assertDatabaseMissing('certum_review_inbox', ['local_cert_id' => $previous->id]);
    }

    public function test_hint_receipt_requires_authenticated_endpoint_and_rejects_changed_body(): void
    {
        config(['certum-review.enabled' => true]);
        $this->setReviewUpstream();
        Cache::put('setting:group_name:callback', ['default' => ['token' => 'example-callback']], 60);
        Queue::fake();
        $event = self::event('example');
        $key = str_repeat('a', 64);
        $body = ['kind' => 'certum_review_v1', 'id' => 82, 'token' => 'example-callback', 'delivery_key' => $key,
            'origin_id' => $event['origin_id'], 'event_id' => $event['event_id'], 'application_ref' => $event['application_ref']];
        $this->post('/callback', $body, ['Idempotency-Key' => $key])->assertOk()->assertJsonPath('data.status', 'stored');
        $this->post('/callback', $body, ['Idempotency-Key' => $key])->assertOk()->assertJsonPath('data.delivery_key', $key);
        $this->post('/callback', array_replace($body, ['id' => 83]), ['Idempotency-Key' => $key])->assertConflict();
        $url = '/callback?kind=certum_review_v1&delivery_key='.$key;
        $this->getJson($url.'&token=example-callback')->assertForbidden();
        $this->getJson($url, ['TOKEN' => 'example-callback'])->assertOk()->assertJsonPath('data.status', 'stored');
        $this->assertDatabaseCount('certum_review_hints', 1);
    }

    protected function setReviewUpstream(): void
    {
        Cache::put('setting:group_name:ca', ['url' => 'https://upstream.example/api/v2', 'token' => 'example-test-token'], 60);
        ReviewState::activate();
    }

    public static function event(string $referId, array $overrides = []): array
    {
        return array_replace([
            'schema_version' => 1,
            'order_seq' => 1,
            'seq' => 1,
            'order_id' => 82,
            'refer_id' => $referId,
            'origin_id' => '20000000-0000-4000-8000-000000000001',
            'event_id' => '10000000-0000-4000-8000-000000000003',
            'application_ref' => '30000000-0000-4000-8000-000000000001',
            'type' => 'rejected',
            'target_event_id' => null,
            'occurred_at' => null,
            'observed_at' => now('UTC')->toISOString(),
            'recorded_at' => now('UTC')->toISOString(),
            'notify' => true,
            'historical' => false,
            'customer_text' => '本次证书申请已被拒绝',
            'via' => ['20000000-0000-4000-8000-000000000001'],
        ], $overrides);
    }
}
