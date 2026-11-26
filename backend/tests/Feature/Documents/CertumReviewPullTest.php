<?php

namespace Tests\Feature\Documents;

use App\Models\ApiToken;
use App\Models\Callback;
use App\Models\NotificationTemplate;
use App\Services\Order\Document\ReviewDelivery;
use App\Services\Order\Document\ReviewPull;
use App\Services\Order\Document\ReviewState;
use App\Utils\Email;
use Database\Seeders\CertumReviewNotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery;
use RuntimeException;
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

    public function test_historical_event_keeps_root_ids_and_is_silent_after_second_hop(): void
    {
        config(['certum-review.enabled' => true]);
        $this->setReviewUpstream();
        $product = $this->createTestProduct(['ca' => 'Certum', 'source' => 'default']);
        $user = $this->createTestUser();
        $first = $this->createTestOrder($user, $product);
        $firstCert = $this->createTestCert($first, ['api_id' => '82', 'status' => 'processing']);
        $second = $this->createTestOrder($this->createTestUser(), $product);
        Queue::fake();
        $event = self::event($firstCert->refer_id, ['type' => 'supplement_required', 'historical' => true, 'notify' => false]);
        Http::fake([
            '*/get?*' => Http::response(['code' => 1, 'data' => ['review_events_v1' => ReviewState::CAPABILITY]]),
            '*/review-events?*' => Http::response(['code' => 1, 'data' => ['through' => 1, 'next_after' => 1, 'has_more' => false, 'items' => [$event]]]),
        ]);
        $pull = app(ReviewPull::class);
        $this->assertSame('done', $pull->page($first->id, 82));

        $token = ApiToken::createToken($user->id);
        $url = '/api/v2/review-events?order_id='.$first->id;
        $response = $this->getJson($url, ['Authorization' => 'Bearer '.$token])->assertOk();
        $projected = $response->json('data.items.0');
        $this->assertSame($event['event_id'], $projected['event_id']);
        $this->assertSame($event['application_ref'], $projected['application_ref']);
        $this->assertSame($first->id, $projected['order_id']);
        $this->assertSame($firstCert->refer_id, $projected['refer_id']);
        $this->assertFalse($projected['notify']);
        $this->assertTrue($projected['historical']);
        $this->assertCount(2, $projected['via']);

        // A distinct instance has its own persistent ID and ledger. Preserve the first-hop response as the fake upstream.
        foreach (['inbox', 'bindings', 'cursors', 'order_streams', 'state'] as $table) {
            DB::table('certum_review_'.$table)->delete();
        }
        $firstCert->update(['refer_id' => 'refer-on-first-isolated-instance']);
        $this->createTestCert($second, ['api_id' => (string) $first->id, 'refer_id' => $projected['refer_id'], 'status' => 'processing']);
        Http::swap(new Factory);
        Http::fake([
            '*/get?*' => Http::response(['code' => 1, 'data' => ['review_events_v1' => ReviewState::CAPABILITY]]),
            '*/review-events?*' => Http::response($response->json()),
        ]);
        $this->assertSame('done', $pull->page($second->id, $first->id));
        $this->assertDatabaseHas('certum_review_inbox', ['event_id' => $event['event_id'], 'local_order_id' => $second->id, 'notify' => false]);
        $this->assertDatabaseCount('certum_review_notifications', 0);
        Queue::assertNothingPushed();

        config(['certum-review.enabled' => false]);
        $this->getJson($url, ['Authorization' => 'Bearer '.$token])->assertNotFound();
    }

    public function test_unknown_callback_only_queries_original_key_even_after_404(): void
    {
        config(['certum-review.enabled' => true]);
        $this->setReviewUpstream();
        $user = $this->createTestUser();
        $order = $this->createTestOrder($user, $this->createTestProduct(['ca' => 'Certum', 'source' => 'default']));
        $cert = $this->createTestCert($order, ['api_id' => '82', 'status' => 'processing']);
        Callback::create(['user_id' => $user->id, 'url' => 'https://8.8.8.8/callback', 'token' => 'destination-example', 'status' => 1]);
        Queue::fake();
        Http::preventStrayRequests();
        $event = self::event($cert->refer_id);
        Http::fake([
            '*/get?*' => Http::response(['code' => 1, 'data' => ['review_events_v1' => ReviewState::CAPABILITY]]),
            '*/review-events?*' => Http::response(['code' => 1, 'data' => ['through' => 1, 'next_after' => 1, 'has_more' => false, 'items' => [$event]]]),
            'https://8.8.8.8/callback*' => fn ($request) => $request->method() === 'POST' ? Http::response([], 503) : Http::response([], 404),
        ]);
        $this->assertSame('done', app(ReviewPull::class)->page($order->id, 82));
        $record = DB::table('certum_review_notifications')->where('channel', 'callback')->first();
        $this->assertNotNull($record);
        $delivery = app(ReviewDelivery::class);
        $delivery->run($record->id);
        $this->travel(5)->minutes();
        $delivery->run($record->id);
        $this->travel(5)->minutes();
        $delivery->run($record->id);
        $this->assertDatabaseHas('certum_review_notifications', ['id' => $record->id, 'status' => 'unknown']);
        $calls = Http::recorded(fn ($request) => str_starts_with($request->url(), 'https://8.8.8.8/callback'))->values();
        $this->assertSame(['POST', 'GET', 'GET'], $calls->map(fn ($pair) => $pair[0]->method())->values()->all());
        $this->assertSame($record->delivery_key, $calls[0][0]->data()['delivery_key']);
        $this->assertStringContainsString('delivery_key='.$record->delivery_key, $calls[1][0]->url());
        $this->assertStringNotContainsString('destination-example', $calls[1][0]->url());
        $this->assertTrue($calls[1][0]->hasHeader('TOKEN', 'destination-example'));
    }

    public function test_mail_is_claimed_once_when_smtp_delivery_could_have_succeeded(): void
    {
        config(['certum-review.enabled' => true]);
        $this->setReviewUpstream();
        $user = $this->createTestUser();
        $order = $this->createTestOrder($user, $this->createTestProduct(['ca' => 'Certum', 'source' => 'default']));
        $cert = $this->createTestCert($order, ['api_id' => '82', 'status' => 'processing']);
        $this->seed(CertumReviewNotificationTemplateSeeder::class);
        NotificationTemplate::where('code', 'certum_application_rejected')->update(['name' => '自定义标题']);
        $this->seed(CertumReviewNotificationTemplateSeeder::class);
        $this->assertDatabaseHas('notification_templates', ['code' => 'certum_application_rejected', 'name' => '自定义标题']);
        Queue::fake();
        $event = self::event($cert->refer_id);
        Http::fake([
            '*/get?*' => Http::response(['code' => 1, 'data' => ['review_events_v1' => ReviewState::CAPABILITY]]),
            '*/review-events?*' => Http::response(['code' => 1, 'data' => ['through' => 1, 'next_after' => 1, 'has_more' => false, 'items' => [$event]]]),
        ]);
        app(ReviewPull::class)->page($order->id, 82);

        $mail = Mockery::mock(Email::class);
        $mail->configured = true;
        $mail->shouldReceive('isSMTP')->once();
        $mail->shouldReceive('isHTML')->once();
        $mail->shouldReceive('addAddress')->once()->with($user->email)->andReturnTrue();
        $mail->shouldReceive('setSubject')->once()->with('自定义标题');
        $mail->shouldReceive('send')->once()->andThrow(new RuntimeException('SMTP response lost'));
        $this->instance(Email::class, $mail);

        $id = DB::table('certum_review_notifications')->where('channel', 'mail')->value('id');
        $delivery = app(ReviewDelivery::class);
        $delivery->run($id);
        $this->travel(5)->minutes();
        $delivery->run($id);
        $this->assertDatabaseHas('certum_review_notifications', ['id' => $id, 'status' => 'unknown']);
        $this->assertSame(1, $user->notifications()->count());
        $this->assertStringContainsString($event['application_ref'], $mail->Body);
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
