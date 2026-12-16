<?php

namespace Tests\Feature\Documents;

use App\Jobs\PullCertumReviewEvents;
use App\Models\ApiToken;
use App\Models\Callback;
use App\Models\NotificationTemplate;
use App\Models\Order;
use App\Models\Task;
use App\Services\Order\Action;
use App\Services\Order\Document\ReviewDelivery;
use App\Services\Order\Document\ReviewEvent;
use App\Services\Order\Document\ReviewPull;
use App\Services\Order\Document\ReviewSource;
use App\Services\Order\Document\ReviewState;
use App\Utils\Email;
use Database\Seeders\CertumReviewNotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;
use Tests\Traits\ActsAsAdmin;
use Tests\Traits\ActsAsUser;
use Tests\Traits\CreatesTestData;

class CertumReviewPullTest extends TestCase
{
    use ActsAsAdmin, ActsAsUser, CreatesTestData, RefreshDatabase;

    public function test_pull_job_has_time_for_three_reads_before_the_lock_expires(): void
    {
        $this->assertSame(95, (new PullCertumReviewEvents(1, 82))->timeout ?? null);
    }

    public function test_late_rejection_keeps_its_original_application_after_rollback(): void
    {
        $this->setReviewUpstream();
        $order = $this->createTestOrder($this->createTestUser(), $this->createTestProduct(['ca' => 'Certum', 'source' => 'default', 'validation_type' => 'ov']));
        $previous = $this->createTestCert($order, ['api_id' => '82', 'status' => 'active']);
        $rejected = $this->createTestCert($order, ['api_id' => '82', 'status' => 'cancelled', 'last_cert_id' => $previous->id]);
        $order->update(['latest_cert_id' => $previous->id]);
        $event = self::event($rejected->refer_id);
        Queue::fake();
        Http::fake([
            '*/review-events?*' => Http::response(['code' => 1, 'data' => ['through' => 1, 'next_after' => 1, 'has_more' => false, 'items' => [$event]]]),
        ]);
        app(ReviewPull::class)->page($order->id, 82);
        $this->assertDatabaseHas('certum_review_inbox', ['event_id' => $event['event_id'], 'local_cert_id' => $rejected->id, 'order_seq' => 1]);
        $this->assertDatabaseMissing('certum_review_inbox', ['local_cert_id' => $previous->id]);
    }

    public function test_hint_receipt_requires_authenticated_endpoint_and_rejects_changed_body(): void
    {
        $this->setReviewUpstream();
        Cache::put('setting:group_name:callback', ['default' => ['token' => 'example-callback']], 60);
        Queue::fake();
        $order = $this->createTestOrder($this->createTestUser(), $this->createTestProduct(['ca' => 'Certum', 'source' => 'default', 'validation_type' => 'ov']));
        $this->createTestCert($order, ['api_id' => '82']);
        $event = self::event('example');
        $key = str_repeat('a', 64);
        $body = ['kind' => 'certum_review_v1', 'id' => 82, 'token' => 'example-callback', 'delivery_key' => $key,
            'origin_id' => $event['origin_id'], 'event_id' => $event['event_id'], 'application_ref' => $event['application_ref']];
        $this->post('/callback', $body, ['Idempotency-Key' => $key])->assertOk()->assertJsonPath('data.status', 'stored');
        Queue::assertPushed(PullCertumReviewEvents::class, 1);
        Cache::store('runtime')->forget('certum-review-probe:'.ReviewSource::identity().':82');
        DB::enableQueryLog();
        $this->post('/callback', $body, ['Idempotency-Key' => $key])->assertOk()->assertJsonPath('data.delivery_key', $key);
        $writes = array_filter(array_column(DB::getQueryLog(), 'query'), fn ($sql) => str_starts_with($sql, 'insert') && str_contains($sql, 'certum_review_hints'));
        DB::disableQueryLog();
        Queue::assertPushed(PullCertumReviewEvents::class, 1);
        $this->assertCount(1, $writes);
        $this->assertStringContainsString('on duplicate key update', array_values($writes)[0]);
        $this->post('/callback', array_replace($body, ['id' => 83]), ['Idempotency-Key' => $key])->assertConflict();
        $url = '/callback?kind=certum_review_v1&delivery_key='.$key;
        $this->getJson($url.'&token=example-callback')->assertForbidden();
        $this->getJson($url, ['TOKEN' => 'example-callback'])->assertOk()->assertJsonPath('data.status', 'stored');
        $this->assertDatabaseCount('certum_review_hints', 1);
    }

    public function test_historical_event_keeps_root_ids_and_is_silent_after_second_hop(): void
    {
        $this->setReviewUpstream(false);
        $product = $this->createTestProduct(['ca' => 'Certum', 'source' => 'default', 'validation_type' => 'ov']);
        $user = $this->createTestUser();
        $first = $this->createTestOrder($user, $product);
        $refer = str_repeat('a', 32);
        $firstCert = $this->createTestCert($first, [
            'api_id' => '82', 'status' => 'processing', 'refer_id' => $refer, 'params' => ['refer_id' => $refer],
        ]);
        $second = $this->createTestOrder($this->createTestUser(), $product);
        Queue::fake();
        $event = self::event($firstCert->refer_id, ['type' => 'supplement_required', 'historical' => true, 'notify' => false]);
        Http::fake([
            '*/review-events?*' => Http::response(['code' => 1, 'data' => ['through' => 1, 'next_after' => 1, 'has_more' => false, 'items' => [$event]]]),
        ]);
        $pull = app(ReviewPull::class);
        $this->travel(1)->minutes();
        DB::enableQueryLog();
        $this->assertSame('done', $pull->page($first->id, 82));
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();
        $this->assertEmpty(array_filter($queries, fn ($sql) => str_starts_with($sql, 'select exists(select * from `certum_review_hints`')));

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
            '*/review-events?*' => Http::response($response->json()),
        ]);
        $this->assertSame('done', $pull->page($second->id, $first->id));
        $this->assertDatabaseHas('certum_review_inbox', ['event_id' => $event['event_id'], 'local_order_id' => $second->id, 'notify' => false]);
        $this->assertDatabaseCount('certum_review_notifications', 0);
        Queue::assertNothingPushed();

    }

    public static function callbackQueries(): array
    {
        return [
            ['', '?'],
            ['?', '?'],
            ['?tenant=a&', '?tenant=a&'],
            ['?tenant=a&tag=x&tag=y&ref=A%2BB%2FC', '?tenant=a&tag=x&tag=y&ref=A%2BB%2FC&'],
        ];
    }

    #[DataProvider('callbackQueries')]
    public function test_unknown_callback_only_queries_original_key_even_after_404(string $query, string $prefix): void
    {
        $this->setReviewUpstream();
        $user = $this->createTestUser();
        $order = $this->createTestOrder($user, $this->createTestProduct(['ca' => 'Certum', 'source' => 'default', 'validation_type' => 'ov']));
        $cert = $this->createTestCert($order, ['api_id' => '82', 'status' => 'processing']);
        $url = 'https://8.8.8.8/callback';
        Callback::create(['user_id' => $user->id, 'url' => $url.$query, 'token' => 'destination-example', 'status' => 1]);
        Queue::fake();
        Http::preventStrayRequests();
        $event = self::event($cert->refer_id);
        Http::fake([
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
        $this->assertSame($url.rtrim($query, '?'), $calls[0][0]->url());
        foreach ([$calls[1][0], $calls[2][0]] as $lookup) {
            $this->assertSame($url.$prefix.'kind=certum_review_v1&delivery_key='.$record->delivery_key, $lookup->url());
            $this->assertTrue($lookup->hasHeader('TOKEN', 'destination-example'));
        }
    }

    public function test_review_callback_rejects_reserved_query_parameters_before_sending(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        foreach (['token', 'password', 'kind', 'delivery_key'] as $name) {
            $callback = new Callback(['url' => 'https://8.8.8.8/callback?tenant=a&'.$name.'=bad']);
            $reason = null;
            $this->assertSame('unknown', app(Action::class)->certumReviewCallback($callback, [], true, $reason));
            $this->assertSame('unsafe_endpoint', $reason);
        }
        Http::assertNothingSent();
    }

    public function test_mail_is_claimed_once_when_smtp_delivery_could_have_succeeded(): void
    {
        $this->setReviewUpstream();
        $user = $this->createTestUser();
        $order = $this->createTestOrder($user, $this->createTestProduct(['ca' => 'Certum', 'source' => 'default', 'validation_type' => 'ov']));
        $cert = $this->createTestCert($order, ['api_id' => '82', 'status' => 'processing']);
        $this->seed(CertumReviewNotificationTemplateSeeder::class);
        NotificationTemplate::where('code', 'certum_application_rejected')->update(['name' => '自定义标题']);
        $this->seed(CertumReviewNotificationTemplateSeeder::class);
        $this->assertDatabaseHas('notification_templates', ['code' => 'certum_application_rejected', 'name' => '自定义标题']);
        Queue::fake();
        $event = self::event($cert->refer_id);
        Http::fake([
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
        $this->assertStringContainsString('订单 '.$order->id, $mail->Body);
        $this->assertStringContainsString('本次证书申请已被拒绝', $mail->Body);
        $this->assertStringContainsString('查看订单详情', $mail->Body);
        $this->assertStringNotContainsString('登录查看订单详情', $mail->Body);
        $this->assertStringNotContainsString($event['application_ref'], $mail->Body);
    }

    public function test_v2_get_exposes_only_additive_capability_for_legacy_consumers(): void
    {
        $user = $this->createTestUser();
        $order = $this->createTestOrder($user, $this->createTestProduct(['ca' => 'Certum', 'source' => 'default', 'validation_type' => 'ov']));
        $order->update(['review_note' => '现有审核意见']);
        $this->createTestCert($order, ['api_id' => '82', 'status' => 'cancelled']);
        Queue::fake();
        $this->setReviewUpstream();
        Http::fake(['*/review-events?*' => Http::response(['code' => 1, 'data' => ['through' => 0, 'next_after' => 0, 'has_more' => false, 'items' => []]])]);
        $this->assertSame('done', app(ReviewPull::class)->page($order->id, 82));
        $this->getJson('/api/v2/get?order_id='.$order->id, ['Authorization' => 'Bearer '.ApiToken::createToken($user->id)])
            ->assertOk()->assertJsonPath('data.review_events_v1.version', 1)
            ->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.review_note', '现有审核意见');
        Http::assertSentCount(1);
        Queue::assertNothingPushed();
    }

    public function test_old_upstream_missing_route_does_not_open_a_review_cursor(): void
    {
        $this->setReviewUpstream(false);
        $order = $this->createTestOrder($this->createTestUser(), $this->createTestProduct(['ca' => 'Certum', 'source' => 'default', 'validation_type' => 'ov']));
        $this->createTestCert($order, ['api_id' => '82', 'status' => 'processing']);
        Http::preventStrayRequests();
        Http::fake(['*/review-events?*' => Http::response(null, 404)]);
        $this->assertSame('unsupported', app(ReviewPull::class)->page($order->id, 82));
        $this->assertDatabaseCount('certum_review_cursors', 0);
        Http::assertSentCount(1);
    }

    public function test_old_upstream_upgrade_keeps_catch_up_silent_and_new_events_live(): void
    {
        $this->freezeTime();
        $this->setReviewUpstream(false);
        $order = $this->createTestOrder($this->createTestUser(), $this->createTestProduct(['ca' => 'Certum', 'source' => 'default', 'validation_type' => 'ov']));
        $cert = $this->createTestCert($order, ['api_id' => '82', 'status' => 'processing']);
        Queue::fake();
        Http::preventStrayRequests();
        $upgraded = false;
        $older = self::event($cert->refer_id, ['type' => 'supplement_required']);
        $event = $older;
        Http::fake([
            '*/review-events?*' => function () use (&$upgraded, &$event) {
                if (! $upgraded) {
                    return Http::response(null, 404);
                }

                return Http::response(['code' => 1, 'data' => [
                    'through' => $event['order_seq'], 'next_after' => $event['order_seq'], 'has_more' => false, 'items' => [$event],
                ]]);
            },
        ]);
        $pull = app(ReviewPull::class);
        $this->assertSame('unsupported', $pull->page($order->id, 82));
        $this->assertSame('unsupported', $pull->page($order->id, 82));
        Http::assertSentCount(1);
        $this->assertDatabaseCount('certum_review_sources', 0);
        $this->assertDatabaseCount('certum_review_cursors', 0);

        $this->travel(5)->minutes();
        $upgraded = true;
        $this->assertSame('done', $pull->page($order->id, 82));
        $this->assertDatabaseHas('certum_review_inbox', ['event_id' => $older['event_id'], 'notify' => false, 'status' => 'projected']);
        $this->assertDatabaseHas('certum_review_cursors', ['after' => 1]);
        $this->assertDatabaseCount('certum_review_notifications', 0);
        Queue::assertNothingPushed();

        $this->travel(5)->minutes();
        $event = self::event($cert->refer_id, [
            'event_id' => '10000000-0000-4000-8000-000000000002',
            'seq' => 2, 'order_seq' => 2, 'type' => 'supplement_required',
        ]);
        $this->assertSame('done', $pull->page($order->id, 82));
        $this->assertDatabaseHas('certum_review_inbox', ['event_id' => $event['event_id'], 'notify' => true]);
        $this->assertDatabaseCount('certum_review_notifications', 2);
        $this->assertDatabaseCount('certum_review_sources', 1);
    }

    public function test_review_hint_ends_only_its_own_unsupported_wait_and_keeps_its_event_live(): void
    {
        $this->freezeTime();
        $this->setReviewUpstream(false);
        $product = $this->createTestProduct(['ca' => 'Certum', 'source' => 'default', 'validation_type' => 'ov']);
        $order = $this->createTestOrder($this->createTestUser(), $product);
        $cert = $this->createTestCert($order, ['api_id' => '82', 'status' => 'processing']);
        $other = $this->createTestOrder($this->createTestUser(), $product);
        $this->createTestCert($other, ['api_id' => '83', 'status' => 'processing']);
        Queue::fake();
        Http::preventStrayRequests();
        $page = null;
        Http::fake(['*/review-events?*' => function () use (&$page) {
            return $page === null ? Http::response(null, 404) : Http::response(['code' => 1, 'data' => $page]);
        }]);
        $pull = app(ReviewPull::class);
        // 连续失败把重试时间拉长，模拟在旧版上游下已经等了很久的订单。
        foreach ([5, 10, 20, 40, 80] as $minutes) {
            $this->assertSame('unsupported', $pull->page($order->id, 82));
            $this->assertSame('unsupported', $pull->page($other->id, 83));
            $this->travel($minutes)->minutes();
        }
        $this->assertSame('unsupported', $pull->page($order->id, 82));
        $this->assertSame('unsupported', $pull->page($other->id, 83));
        Http::assertSentCount(12);
        $this->assertDatabaseCount('certum_review_sources', 0);
        $otherRetry = DB::table('certum_review_capabilities')->where('upstream_order_id', 83)->value('retry_at');

        // 上游升级后产生两条事件，只有第二条发来了审核回调。
        $this->travel(1)->minutes();
        $backlog = self::event($cert->refer_id, ['type' => 'supplement_required']);
        $hinted = self::event($cert->refer_id, [
            'event_id' => '10000000-0000-4000-8000-000000000004', 'seq' => 2, 'order_seq' => 2,
            'type' => 'supplement_required', 'target_event_id' => $backlog['event_id'],
        ]);
        $page = ['through' => 2, 'next_after' => 2, 'has_more' => false, 'items' => [$backlog, $hinted]];
        $this->travel(1)->minutes();
        $this->assertSame('unsupported', $pull->page($order->id, 82));
        Http::assertSentCount(12);

        $key = str_repeat('b', 64);
        Cache::put('setting:group_name:callback', ['default' => ['token' => 'example-callback']], 60);
        $this->post('/callback', ['kind' => 'certum_review_v1', 'id' => 82, 'token' => 'example-callback', 'delivery_key' => $key,
            'origin_id' => $hinted['origin_id'], 'event_id' => $hinted['event_id'], 'application_ref' => $hinted['application_ref'],
        ], ['Idempotency-Key' => $key])->assertOk()->assertJsonPath('data.status', 'stored');
        Queue::assertPushed(PullCertumReviewEvents::class, fn ($job) => $job->orderId === $order->id && $job->upstreamOrderId === 82);
        // 同一上游下的另一张订单仍按自己的重试时间等待。
        $this->assertDatabaseHas('certum_review_capabilities', ['upstream_order_id' => 83, 'status' => 'unsupported', 'retry_at' => $otherRetry]);
        $this->assertSame('unsupported', $pull->page($other->id, 83));

        $this->assertSame('done', $pull->page($order->id, 82));
        // 这是本级从该上游拿到的第一页：没有回调的积压事件静默，有回调的那条照常通知。
        $this->assertDatabaseHas('certum_review_inbox', ['event_id' => $backlog['event_id'], 'notify' => false]);
        $this->assertDatabaseHas('certum_review_inbox', ['event_id' => $hinted['event_id'], 'notify' => true, 'status' => 'projected']);
    }

    public function test_review_hint_does_not_shorten_rate_limit_or_auth_waits(): void
    {
        $this->freezeTime();
        $this->setReviewUpstream(false);
        $order = $this->createTestOrder($this->createTestUser(), $this->createTestProduct(['ca' => 'Certum', 'source' => 'default', 'validation_type' => 'ov']));
        $cert = $this->createTestCert($order, ['api_id' => '82', 'status' => 'processing']);
        Queue::fake();
        Http::preventStrayRequests();
        Http::fake(['*/review-events?*' => Http::response(null, 429, ['Retry-After' => '600'])]);
        $pull = app(ReviewPull::class);
        $this->assertSame('unavailable', $pull->page($order->id, 82));
        $retry = DB::table('certum_review_capabilities')->where('upstream_order_id', 82)->value('retry_at');
        $this->assertNotNull($retry);

        $event = self::event($cert->refer_id, ['type' => 'supplement_required']);
        $key = str_repeat('c', 64);
        Cache::put('setting:group_name:callback', ['default' => ['token' => 'example-callback']], 60);
        $this->post('/callback', ['kind' => 'certum_review_v1', 'id' => 82, 'token' => 'example-callback', 'delivery_key' => $key,
            'origin_id' => $event['origin_id'], 'event_id' => $event['event_id'], 'application_ref' => $event['application_ref'],
        ], ['Idempotency-Key' => $key])->assertOk();
        $this->assertDatabaseHas('certum_review_capabilities', ['upstream_order_id' => 82, 'status' => 'rate_limited', 'retry_at' => $retry]);
        $this->assertSame('unavailable', $pull->page($order->id, 82));
        Http::assertSentCount(1);
    }

    public function test_legacy_downstream_acknowledges_two_hints_with_one_existing_sync_task(): void
    {
        $this->setReviewUpstream();
        $product = $this->createTestProduct(['ca' => 'Certum', 'source' => 'default', 'validation_type' => 'ov']);
        $user = $this->createTestUser();
        $order = $this->createTestOrder($user, $product);
        $downstream = $this->createTestOrder($this->createTestUser(), $product);
        $cert = $this->createTestCert($order, ['api_id' => '82', 'status' => 'processing']);
        $this->createTestCert($downstream, ['api_id' => (string) $order->id, 'status' => 'processing']);
        Callback::create(['user_id' => $user->id, 'url' => 'https://8.8.8.8/callback', 'token' => 'legacy-token', 'status' => 1]);
        Cache::put('setting:group_name:callback', ['default' => ['token' => 'legacy-token', 'id_field' => 'id']], 60);
        Queue::fake();
        Http::preventStrayRequests();
        $first = self::event($cert->refer_id, ['type' => 'supplement_required']);
        $second = array_replace($first, ['seq' => 2, 'order_seq' => 2, 'event_id' => '10000000-0000-4000-8000-000000000002']);
        $calls = 0;
        Http::fake([
            '*/review-events?*' => Http::response(['code' => 1, 'data' => [
                'through' => 2, 'next_after' => 2, 'has_more' => false, 'items' => [$first, $second],
            ]]),
            'https://8.8.8.8/callback' => function ($request) use (&$calls) {
                $calls++;
                $body = $request->data();
                $this->assertSame('certum_review_v1', $body['kind']);
                // The old endpoint ignores kind and the other review fields.
                unset($body['kind']);
                $reply = $this->post('/callback', $body)->assertOk()->assertJsonPath('code', 1);

                return Http::response($reply->json());
            },
        ]);
        $this->assertSame('done', app(ReviewPull::class)->page($order->id, 82));
        $ids = DB::table('certum_review_notifications')->where('channel', 'callback')->pluck('id');
        $this->assertCount(2, $ids);
        foreach ($ids as $id) {
            $this->travel(10)->seconds();
            app(ReviewDelivery::class)->run($id);
            app(ReviewDelivery::class)->run($id);
            $this->assertDatabaseHas('certum_review_notifications', ['id' => $id, 'status' => 'legacy_ack']);
        }
        $this->assertSame(2, $calls);
        $this->assertSame(1, Task::where('order_id', $downstream->id)->where('action', 'sync')->count());
        $this->assertDatabaseCount('certum_review_hints', 0);
    }

    public function test_page_interruption_keeps_frozen_window_and_reorders_application_sequence(): void
    {
        $this->setReviewUpstream();
        $order = $this->createTestOrder($this->createTestUser(), $this->createTestProduct(['ca' => 'Certum', 'source' => 'default', 'validation_type' => 'ov']));
        $cert = $this->createTestCert($order, ['api_id' => '82', 'status' => 'processing']);
        Queue::fake();
        $second = self::event($cert->refer_id, ['type' => 'supplement_required', 'seq' => 2]);
        $first = array_replace($second, ['seq' => 1, 'order_seq' => 2, 'event_id' => '10000000-0000-4000-8000-000000000001']);
        $firstPage = ['code' => 1, 'data' => ['through' => 2, 'next_after' => 1, 'has_more' => true, 'items' => [$second]]];
        $secondPage = ['code' => 1, 'data' => ['through' => 2, 'next_after' => 2, 'has_more' => false, 'items' => [$first]]];
        Http::fake([
            '*/review-events?*' => Http::sequence()->push($firstPage)->push([], 503)->push($secondPage),
        ]);
        $pull = app(ReviewPull::class);
        $this->assertSame('more', $pull->page($order->id, 82));
        $this->assertDatabaseHas('certum_review_inbox', ['event_id' => $second['event_id'], 'status' => 'waiting']);
        $this->assertSame('unavailable', $pull->page($order->id, 82));
        $this->assertDatabaseHas('certum_review_cursors', ['after' => 1, 'through' => 2]);
        $this->travel(31)->seconds();
        $this->assertSame('done', $pull->page($order->id, 82));
        $this->assertDatabaseHas('certum_review_inbox', ['event_id' => $first['event_id'], 'order_seq' => 1]);
        $this->assertDatabaseHas('certum_review_inbox', ['event_id' => $second['event_id'], 'order_seq' => 2]);
        $this->assertDatabaseCount('certum_review_notifications', 4);
        $this->assertDatabaseHas('certum_review_cursors', ['after' => 2, 'through' => null]);
    }

    public function test_unbound_event_seen_via_another_order_cannot_block_the_exact_application(): void
    {
        $this->setReviewUpstream();
        $product = $this->createTestProduct(['ca' => 'Certum', 'source' => 'default', 'validation_type' => 'ov']);
        $wrong = $this->createTestOrder($this->createTestUser(), $product);
        $right = $this->createTestOrder($this->createTestUser(), $product);
        $this->createTestCert($wrong, ['api_id' => '82', 'status' => 'processing']);
        $cert = $this->createTestCert($right, ['api_id' => '82', 'status' => 'processing']);
        Queue::fake();
        $event = self::event($cert->refer_id);
        Http::fake([
            '*/review-events?*' => Http::response(['code' => 1, 'data' => ['through' => 1, 'next_after' => 1, 'has_more' => false, 'items' => [$event]]]),
        ]);
        $pull = app(ReviewPull::class);
        $this->assertSame('done', $pull->page($wrong->id, 82));
        $this->assertDatabaseHas('certum_review_inbox', ['event_id' => $event['event_id'], 'status' => 'unbound']);
        $this->assertDatabaseCount('certum_review_notifications', 0);
        $this->assertSame('done', $pull->page($right->id, 82));
        $this->assertDatabaseHas('certum_review_inbox', ['event_id' => $event['event_id'], 'local_order_id' => $right->id, 'local_cert_id' => $cert->id, 'status' => 'projected']);
        $this->assertDatabaseMissing('certum_review_notifications', ['user_id' => $wrong->user_id]);
    }

    #[DataProvider('timelineRoles')]
    public function test_order_timeline_shares_history_but_only_admin_gets_delivery_status(bool $admin, array $notices = []): void
    {
        $this->setReviewUpstream();
        $user = $this->createTestUser();
        $order = $this->createTestOrder($user, $this->createTestProduct(['ca' => 'Certum', 'source' => 'default', 'validation_type' => 'ov']));
        $cert = $this->createTestCert($order, ['api_id' => '82', 'status' => 'processing']);
        Queue::fake();
        $event = self::event($cert->refer_id);
        $items = [$event];
        foreach ($notices as $type => [$label, $text]) {
            $seq = count($items) + 1;
            $items[] = self::event($cert->refer_id, [
                'type' => $type, 'customer_text' => $text,
                'seq' => $seq - 1, 'order_seq' => $seq, 'event_id' => (string) Str::uuid(),
            ]);
        }
        Http::fake([
            '*/review-events?*' => Http::response(['code' => 1, 'data' => [
                ...($notices === [] ? [] : ['review_stream' => 2]),
                'through' => count($items), 'next_after' => count($items), 'has_more' => false, 'items' => $items,
            ]]),
        ]);
        $this->assertSame('done', app(ReviewPull::class)->page($order->id, 82));
        $actor = $admin ? $this->actingAsAdmin() : $this->actingAsUser($user);
        $prefix = $admin ? '/api/admin' : '/api';
        $response = $actor->getJson($prefix.'/order/certum-review-timeline/'.$order->id)
            ->assertOk()->assertJsonPath('data.items.0.application_ref', $event['application_ref']);
        $response->assertJsonCount(count($items), 'data.items');
        $index = 1;
        foreach ($notices as $type => [$label, $text]) {
            $response->assertJsonPath("data.items.$index.type", $type)
                ->assertJsonPath("data.items.$index.label", $label)
                ->assertJsonPath("data.items.$index.customer_text", $text);
            $index++;
        }
        if ($admin) {
            $response->assertJsonCount(2, 'data.items.0.channels');
        } else {
            $response->assertJsonMissingPath('data.items.0.channels');
        }
    }

    public static function timelineRoles(): array
    {
        $notices = [
            'validation_email_sent' => ['验证邮件已发送', 'Certum 已向 someone@example.com 发送验证邮件，请查收并直接回复该邮件完成验证。'],
            'verification_passed' => ['验证已通过', 'Certum 已完成验证，证书即将签发。'],
        ];

        return [[true], [false], [true, $notices], [false, $notices]];
    }

    #[DataProvider('notificationTypes')]
    public function test_each_manager_notifies_its_direct_account_once(string $type, string $text, ?string $propagatedText = null): void
    {
        $this->freezeTime();
        $this->setReviewUpstream();
        $this->seed(CertumReviewNotificationTemplateSeeder::class);
        $product = $this->createTestProduct(['ca' => 'Certum', 'source' => 'default', 'validation_type' => 'ov']);
        $firstUser = $this->createTestUser();
        $secondUser = $this->createTestUser();
        $first = $this->createTestOrder($firstUser, $product);
        $second = $this->createTestOrder($secondUser, $product);
        $refer = str_repeat('c', 32);
        $firstCert = $this->createTestCert($first, [
            'api_id' => '82', 'status' => 'processing', 'refer_id' => $refer, 'params' => ['refer_id' => $refer],
        ]);
        $firstUrl = 'https://8.8.8.8/callback';
        $secondUrl = 'https://1.1.1.1/callback';
        Callback::create(['user_id' => $firstUser->id, 'url' => $firstUrl, 'token' => 'layer-one', 'status' => 1]);
        Callback::create(['user_id' => $secondUser->id, 'url' => $secondUrl, 'token' => 'layer-two', 'status' => 1]);
        Queue::fake();

        $event = self::event($refer, ['type' => $type, 'customer_text' => $text]);
        $items = $this->withReviewTarget($event);
        $event = end($items);
        $through = count($items);
        $original = ['code' => 1, 'data' => ['through' => $through, 'next_after' => $through, 'has_more' => false, 'items' => $items]];
        if (ReviewEvent::isMailNotice($type)) {
            $original['data']['review_stream'] = 2;
        }
        $current = $original;
        $callbacks = [];
        Http::preventStrayRequests();
        Http::fake([
            '*/review-events?*' => function ($request) use (&$current) {
                parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
                $page = $current;
                $page['data']['items'] = array_slice($page['data']['items'], (int) $query['after']);

                return Http::response($page);
            },
            '*/callback' => function ($request) use (&$callbacks) {
                $callbacks[] = $request->data() + ['url' => $request->url()];

                return Http::response(['code' => 1, 'data' => ['delivery_key' => $request['delivery_key'], 'status' => 'stored']]);
            },
        ]);
        $mail = Mockery::mock(Email::class);
        $mail->configured = true;
        $mail->shouldReceive('isSMTP')->twice();
        $mail->shouldReceive('isHTML')->twice();
        $mail->shouldReceive('addAddress')->once()->with($firstUser->email)->andReturnTrue();
        $mail->shouldReceive('addAddress')->once()->with($secondUser->email)->andReturnTrue();
        $mail->shouldReceive('setSubject')->twice();
        $mail->shouldReceive('send')->twice()->andReturnTrue();
        $this->instance(Email::class, $mail);

        $pull = app(ReviewPull::class);
        $this->assertSame('done', $pull->page($first->id, 82));
        $this->assertSame('done', $pull->page($first->id, 82));
        $token = ApiToken::createToken($firstUser->id);
        $current = $this->getJson('/api/v2/review-events?review_stream=2&order_id='.$first->id, ['Authorization' => 'Bearer '.$token])->assertOk()->json();
        $this->deliverForAccount($firstUser->id);
        $downstream = $current['data']['items'][$through - 1];
        $this->assertTrue($downstream['notify']);
        $this->assertSame($first->id, $downstream['order_id']);
        $this->assertSame($type, $downstream['type']);
        $this->assertSame($propagatedText ?? $text, $downstream['customer_text']);
        $this->assertSame($event['seq'], $downstream['seq']);
        $this->assertSame($event['target_event_id'], $downstream['target_event_id']);
        $this->assertSame($event['event_id'], $downstream['event_id']);
        $expectedKeys = ReviewEvent::isMailNotice($type)
            ? array_keys($event)
            : [...array_keys($event), 'legacy_order_seq'];
        $this->assertEqualsCanonicalizing($expectedKeys, array_keys($downstream));

        // Simulate the independent second instance installing an empty ledger from its upstream API.
        foreach (['inbox', 'bindings', 'cursors', 'order_streams', 'state', 'notifications'] as $table) {
            DB::table('certum_review_'.$table)->delete();
        }
        auth()->forgetGuards();
        Order::clearBootedModels();
        Cache::put('setting:group_name:ca', ['url' => 'https://first-manager.example/api/v2', 'token' => $token], 60);
        ReviewState::connectedAt(ReviewSource::identity(), now('UTC')->format('Y-m-d H:i:s.u'));
        $firstCert->update(['refer_id' => 'original-instance-refer']);
        $this->createTestCert($second, ['api_id' => (string) $first->id, 'refer_id' => $refer, 'status' => 'approving']);
        $this->assertSame('done', $pull->page($second->id, $first->id));
        $this->assertSame('done', $pull->page($second->id, $first->id));
        $this->getJson('/api/v2/review-events?review_stream=2&order_id='.$second->id,
            ['Authorization' => 'Bearer '.ApiToken::createToken($secondUser->id)])->assertOk();
        $this->deliverForAccount($secondUser->id);

        $this->assertSame([$firstUrl, $secondUrl], array_column($callbacks, 'url'));
        $this->assertSame([$first->id, $second->id], array_map('intval', array_column($callbacks, 'id')));
        $this->assertSame([$event['event_id'], $event['event_id']], array_column($callbacks, 'event_id'));
        $this->assertNotSame($callbacks[0]['delivery_key'], $callbacks[1]['delivery_key']);
        $this->assertSame(1, $firstUser->notifications()->count());
        $this->assertSame(1, $secondUser->notifications()->count());
    }

    public static function notificationTypes(): array
    {
        return [
            ['supplement_required', '请补交地址证明。'],
            ['rejected', '忽略上游拒绝文案', '本次证书申请已被拒绝'],
            ['accepted', '忽略上游受理文案', '已受理'],
            ['validation_email_sent', 'Certum 已向 someone@example.com 发送验证邮件，请查收并直接回复该邮件完成验证。'],
            ['verification_passed', 'Certum 已完成验证，证书即将签发。'],
        ];
    }

    public function test_supplement_resolution_advances_the_stream_without_notifying(): void
    {
        $this->freezeTime();
        $this->setReviewUpstream();
        $user = $this->createTestUser();
        $order = $this->createTestOrder($user, $this->createTestProduct(['ca' => 'Certum', 'source' => 'default', 'validation_type' => 'ov']));
        $cert = $this->createTestCert($order, ['api_id' => '82', 'status' => 'processing']);
        $items = $this->withReviewTarget(self::event($cert->refer_id, ['type' => 'supplement_resolved']));
        $resolved = $items[1];
        $items[] = self::event($cert->refer_id, [
            'type' => 'accepted', 'event_id' => (string) Str::uuid(), 'seq' => 3, 'order_seq' => 3,
        ]);
        Queue::fake();
        Http::fake(['*/review-events?*' => Http::response(self::progressPage($items))]);
        $this->assertSame('done', app(ReviewPull::class)->page($order->id, 82));
        $this->assertDatabaseHas('certum_review_cursors', ['local_order_id' => $order->id, 'after' => 3]);
        $this->assertDatabaseHas('certum_review_inbox', [
            'event_id' => $resolved['event_id'], 'order_seq' => 2, 'status' => 'projected', 'notify' => false,
        ]);
        $this->assertDatabaseMissing('certum_review_notifications', ['event_id' => $resolved['event_id']]);
        $this->assertDatabaseHas('certum_review_notifications', ['event_id' => $items[2]['event_id'], 'channel' => 'mail']);

        // 旧版已投影且仍在等待模板的解除通知也应收口，不再尝试发送。
        $inbox = DB::table('certum_review_inbox')->where('event_id', $resolved['event_id']);
        $inbox->update(['notify' => true]);
        $deliveryId = DB::table('certum_review_notifications')->insertGetId([
            'inbox_id' => $inbox->value('id'), 'origin_id' => $resolved['origin_id'], 'event_id' => $resolved['event_id'],
            'user_id' => $user->id, 'channel' => 'mail', 'destination_id' => $user->id,
            'destination_sha256' => hash('sha256', $user->email), 'delivery_key' => str_repeat('a', 64),
            'status' => 'waiting_template', 'created_at' => now('UTC'),
        ]);
        app(ReviewDelivery::class)->run($deliveryId);
        $this->assertDatabaseHas('certum_review_notifications', ['id' => $deliveryId, 'status' => 'skipped_inactive']);
        $this->assertSame(0, $user->notifications()->count());

        $this->getJson('/api/v2/review-events?order_id='.$order->id, ['Authorization' => 'Bearer '.ApiToken::createToken($user->id)])
            ->assertOk()->assertJsonPath('data.next_after', 3)
            ->assertJsonPath('data.items.1.event_id', $resolved['event_id'])
            ->assertJsonPath('data.items.1.target_event_id', $items[0]['event_id'])
            ->assertJsonPath('data.items.1.notify', false)
            ->assertJsonPath('data.items.2.notify', true);
        $this->actingAsUser($user)->getJson('/api/order/certum-review-timeline/'.$order->id)
            ->assertOk()->assertJsonPath('data.items.0.type', 'supplement_required')
            ->assertJsonPath('data.items.0.state', 'resolved');
    }

    public function test_acceptance_rechecks_current_certificate_and_template_status(): void
    {
        $this->freezeTime();
        $this->setReviewUpstream();
        $this->seed(CertumReviewNotificationTemplateSeeder::class);
        $user = $this->createTestUser();
        $order = $this->createTestOrder($user, $this->createTestProduct(['ca' => 'Certum', 'source' => 'default', 'validation_type' => 'ov']));
        $cert = $this->createTestCert($order, ['api_id' => '82', 'status' => 'processing']);
        $event = self::event($cert->refer_id, ['type' => 'accepted']);
        Queue::fake();
        Http::fake(['*/review-events?*' => Http::response(self::progressPage([$event]))]);
        $this->assertSame('done', app(ReviewPull::class)->page($order->id, 82));
        $deliveryId = DB::table('certum_review_notifications')->where('event_id', $event['event_id'])->where('channel', 'mail')->value('id');
        $this->assertNotNull($deliveryId);

        $token = ApiToken::createToken($user->id);
        $feed = fn () => $this->getJson('/api/v2/review-events?order_id='.$order->id, ['Authorization' => 'Bearer '.$token])->assertOk();
        $cert->update(['status' => 'approving']);
        $feed()->assertJsonPath('data.items.0.notify', true);
        $this->actingAsUser($user)->getJson('/api/order/certum-review-timeline/'.$order->id)
            ->assertOk()->assertJsonPath('data.items.0.type', 'accepted')
            ->assertJsonPath('data.items.0.customer_text', '材料已审核并提交 CA');

        // 审核进度邮件不提供用户侧独立开关，由管理员模板状态控制。
        $this->getJson('/api/setting/notification-preferences')->assertOk()
            ->assertJsonMissingPath('data.certum_materials_accepted');
        NotificationTemplate::where('code', 'certum_materials_accepted')->firstOrFail()->update(['status' => 0]);
        $feed()->assertJsonPath('data.items.0.notify', true);
        app(ReviewDelivery::class)->run($deliveryId);
        $this->assertDatabaseHas('certum_review_notifications', ['id' => $deliveryId, 'status' => 'skipped_template_disabled']);
        $this->assertSame(0, $user->notifications()->count());
    }

    #[DataProvider('inactiveReviewProgress')]
    public function test_stale_review_progress_never_notifies(string $type, string $condition): void
    {
        $this->freezeTime();
        $this->setReviewUpstream();
        $user = $this->createTestUser();
        $order = $this->createTestOrder($user, $this->createTestProduct(['ca' => 'Certum', 'source' => 'default', 'validation_type' => 'ov']));
        $cert = $this->createTestCert($order, ['api_id' => '82', 'status' => 'processing']);
        $items = $this->withReviewTarget(self::event($cert->refer_id, ['type' => $type, 'notify' => $condition !== 'silent']));
        $eventIndex = count($items) - 1;
        $eventId = $items[$eventIndex]['event_id'];
        $templateCode = $type === 'accepted' ? 'certum_materials_accepted' : 'certum_supplement_resolved';
        if ($condition === 'silent') {
            NotificationTemplate::where('code', $templateCode)->delete();
        }
        Queue::fake();
        Http::fake([
            '*/review-events?*' => function () use (&$items) {
                return Http::response(self::progressPage($items));
            },
        ]);
        $pull = app(ReviewPull::class);
        $this->assertSame('done', $pull->page($order->id, 82));
        $this->assertDatabaseHas('certum_review_inbox', ['event_id' => $eventId, 'status' => 'projected']);

        if ($condition === 'active') {
            $cert->update(['status' => 'active']);
        } elseif ($condition === 'previous') {
            $this->createTestCert($order, ['api_id' => '83', 'status' => 'processing', 'last_cert_id' => $cert->id]);
        }

        if ($condition === 'silent') {
            $this->seed(CertumReviewNotificationTemplateSeeder::class);
            $this->assertDatabaseHas('notification_templates', ['code' => $templateCode, 'status' => 1]);
            // 即使后续上游重放时打开 notify，原投影的静默决定也要保留。
            $items[$eventIndex]['notify'] = true;
            DB::table('certum_review_cursors')->where('local_order_id', $order->id)->delete();
            $this->assertSame('done', $pull->page($order->id, 82));
            $this->assertDatabaseHas('certum_review_inbox', ['event_id' => $eventId, 'status' => 'projected', 'notify' => false]);
            $this->assertDatabaseMissing('certum_review_notifications', ['event_id' => $eventId]);
        } elseif ($type === 'supplement_resolved') {
            $this->assertDatabaseMissing('certum_review_notifications', ['event_id' => $eventId]);
        } else {
            $deliveryId = DB::table('certum_review_notifications')->where('event_id', $eventId)->where('channel', 'mail')->value('id');
            $this->assertNotNull($deliveryId);
            app(ReviewDelivery::class)->run($deliveryId);
            $this->assertDatabaseHas('certum_review_notifications', ['id' => $deliveryId, 'status' => 'skipped_inactive']);
        }
        $token = ApiToken::createToken($user->id);
        $this->getJson('/api/v2/review-events?order_id='.$order->id, ['Authorization' => 'Bearer '.$token])
            ->assertOk()->assertJsonPath("data.items.$eventIndex.notify", false);
        $this->assertSame(0, $user->notifications()->count());
    }

    public static function inactiveReviewProgress(): array
    {
        return [
            ['accepted', 'active'],
            ['accepted', 'previous'],
            ['accepted', 'silent'],
            ['supplement_resolved', 'active'],
            ['supplement_resolved', 'previous'],
            ['supplement_resolved', 'silent'],
        ];
    }

    private static function progressPage(array $items): array
    {
        return ['code' => 1, 'data' => [
            'through' => count($items), 'next_after' => count($items), 'has_more' => false, 'items' => $items,
        ]];
    }

    private function withReviewTarget(array $event): array
    {
        if ($event['type'] !== 'supplement_resolved') {
            return [$event];
        }
        $target = array_replace($event, [
            'type' => 'supplement_required',
            'event_id' => '10000000-0000-4000-8000-000000000004',
            'notify' => false,
        ]);

        return [$target, array_replace($event, ['order_seq' => 2, 'seq' => 2, 'target_event_id' => $target['event_id']])];
    }

    private function deliverForAccount(int $userId): void
    {
        $deliveries = DB::table('certum_review_notifications')->where('user_id', $userId)->orderBy('id')->pluck('id');
        $this->assertCount(2, $deliveries);
        foreach ($deliveries as $id) {
            app(ReviewDelivery::class)->run($id);
            app(ReviewDelivery::class)->run($id);
            $this->assertDatabaseHas('certum_review_notifications', ['id' => $id, 'status' => 'acknowledged']);
        }
    }

    protected function setReviewUpstream(bool $connected = true): void
    {
        Cache::forever('setting:group_name:ca', ['url' => 'https://upstream.example/api/v2', 'token' => 'example-test-token']);
        if ($connected) {
            ReviewState::connectedAt(ReviewSource::identity(), now('UTC')->format('Y-m-d H:i:s.u'));
        }
    }

    public static function event(string $referId, array $overrides = []): array
    {
        if (in_array($overrides['type'] ?? '', ['validation_email_sent', 'verification_passed'], true)) {
            $overrides += ['prior_legacy_seq' => 0];
        }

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
