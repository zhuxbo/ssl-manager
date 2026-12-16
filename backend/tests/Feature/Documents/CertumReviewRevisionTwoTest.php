<?php

namespace Tests\Feature\Documents;

use App\Jobs\DeliverCertumReviewEvent;
use App\Jobs\PullCertumReviewEvents;
use App\Models\ApiToken;
use App\Models\Callback;
use App\Models\Cert;
use App\Models\NotificationTemplate;
use App\Models\Product;
use App\Services\Order\Document\ReviewCapability;
use App\Services\Order\Document\ReviewDelivery;
use App\Services\Order\Document\ReviewEvent;
use App\Services\Order\Document\ReviewPull;
use App\Services\Order\Document\ReviewSource;
use App\Services\Order\Document\ReviewSourceRebind;
use App\Services\Order\Document\ReviewState;
use App\Support\ApiErrorCode;
use App\Utils\Email;
use Database\Seeders\CertumReviewNotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\CreatesTestData;

class CertumReviewRevisionTwoTest extends TestCase
{
    use CreatesTestData, RefreshDatabase;

    #[DataProvider('fixturePages')]
    public function test_projects_authoritative_page_with_original_roots(string $vector, int $upstream): void
    {
        $this->configureUpstream();
        $fixture = $this->fixture()[$vector];
        $order = $this->createTestOrder($this->createTestUser(), $this->product(), ['id' => 182]);
        $refer = $fixture['data']['items'][0]['refer_id'];
        $this->createTestCert($order, ['api_id' => (string) $upstream, 'refer_id' => $refer, 'params' => ['refer_id' => $refer], 'status' => 'processing']);
        Http::fake(['*/review-events?*' => Http::response($fixture)]);
        $this->assertSame('done', app(ReviewPull::class)->page($order->id, $upstream));
        $token = ApiToken::createToken($order->user_id);
        $this->getJson('/api/v2/review-events?order_id='.$order->id, ['Authorization' => 'Bearer '.$token])
            ->assertOk()->assertJsonCount(5, 'data.items')
            ->assertJsonPath('data.items.0.notify', false)
            ->assertJsonPath('data.items.2.target_event_id', $fixture['data']['items'][0]['event_id'])
            ->assertJsonPath('data.items.2.notify', false)
            ->assertJsonPath('data.items.3.customer_text', $fixture['data']['items'][3]['customer_text'])
            ->assertJsonPath('data.items.4.customer_text', $fixture['data']['items'][4]['customer_text']);
    }

    public static function fixturePages(): array
    {
        return [['v2_page', 82], ['m1_page', 182]];
    }

    public function test_bad_items_do_not_block_other_applications_or_cursor(): void
    {
        $this->configureUpstream();
        $page = $this->fixture()['invalid_item_page'];
        [$first, $invalid, $other] = $page['data']['items'];
        $missing = array_replace($invalid, ['order_seq' => 3, 'seq' => 3]);
        unset($missing['event_id']);
        $other = array_replace($other, ['order_id' => 82, 'order_seq' => 4, 'refer_id' => 'other-refer']);
        $page['data'] = ['through' => 4, 'next_after' => 4, 'has_more' => false, 'items' => [$first, $invalid, $missing, $other]];
        $order = $this->createTestOrder($this->createTestUser(), $this->product());
        $this->createTestCert($order, ['api_id' => '82', 'refer_id' => $first['refer_id']]);
        $this->createTestCert($order, ['api_id' => '82', 'refer_id' => $other['refer_id']]);
        Http::fake(['*/review-events?*' => Http::response($page)]);
        $this->assertSame('done', app(ReviewPull::class)->page($order->id, 82));
        $this->assertDatabaseCount('certum_review_quarantine', 2);
        $this->assertDatabaseHas('certum_review_inbox', ['event_id' => $other['event_id'], 'status' => 'projected']);
        $this->assertDatabaseHas('certum_review_cursors', ['after' => 4]);
    }

    public function test_capability_probe_is_order_scoped_and_reuses_empty_page(): void
    {
        $this->configureUpstream();
        $user = $this->createTestUser();
        $product = $this->product();
        $old = $this->createTestOrder($user, $product);
        $supported = $this->createTestOrder($user, $product);
        $this->createTestCert($old, ['api_id' => '82']);
        $this->createTestCert($supported, ['api_id' => '83']);
        Http::fake(['*/review-events?*' => fn ($request) => str_contains($request->url(), 'order_id=82')
            ? Http::response(null, 404)
            : Http::response(['code' => 1, 'data' => ['through' => 0, 'next_after' => 0, 'has_more' => false, 'items' => []]])]);
        $token = ApiToken::createToken($user->id);
        $headers = ['Authorization' => 'Bearer '.$token];
        $prefix = '/api/v2/review-events?order_id=';
        $this->getJson($prefix.$supported->id, $headers)->assertStatus(503)->assertHeader('Retry-After', '30');
        Http::assertNothingSent();
        $pull = app(ReviewPull::class);
        $this->assertSame('unsupported', $pull->page($old->id, 82));
        $this->assertSame('unsupported', $pull->page($old->id, 82));
        $this->assertSame('done', $pull->page($supported->id, 83));
        Http::assertSentCount(2);
        $this->getJson($prefix.$old->id, $headers)->assertNotFound();
        $this->getJson($prefix.$supported->id, $headers)->assertOk()->assertJsonPath('data.items', []);
        $source = ReviewSource::identity();
        ReviewCapability::fail($source, 83, 'unavailable', null);
        $this->assertTrue(ReviewSource::confirmed($supported->id, 83));
        $this->getJson($prefix.$supported->id, $headers)->assertOk();
        ReviewCapability::fail($source, 83, 'unsupported', null);
        $this->assertFalse(ReviewSource::confirmed($supported->id, 83));
        $this->getJson($prefix.$supported->id, $headers)->assertNotFound();
        // 测试版可能留下已确认过、但最后一次探测返回 404 的记录。
        DB::table('certum_review_capabilities')->where('upstream_order_id', 83)->update(['verified_at' => now()]);
        $this->assertFalse(ReviewSource::confirmed($supported->id, 83));
        $this->getJson($prefix.$supported->id, $headers)->assertNotFound();
        $this->travel(6)->minutes();
        Queue::fake();
        $this->getJson($prefix.$supported->id, $headers)->assertNotFound();
        Queue::assertPushed(PullCertumReviewEvents::class, fn ($job) => $job->upstreamOrderId === 83);
        ReviewCapability::fail($source, 83, 'unavailable', null);
        $this->assertFalse(ReviewSource::confirmed($supported->id, 83));
        $this->getJson($prefix.$supported->id, $headers)->assertStatus(503);
        ReviewCapability::confirm($source, 83);
        $this->assertTrue(ReviewSource::confirmed($supported->id, 83));
        $this->getJson($prefix.$supported->id.'&application_ref=10000000-0000-4000-8000-000000000073', $headers)->assertNotFound();
    }

    public function test_source_is_stable_during_token_rotation(): void
    {
        $this->configureUpstream('HTTPS://EXAMPLE.invalid:443/api/%2F/');
        $source = ReviewSource::identity();
        $this->configureUpstream('https://example.invalid/api/%2F', 'rotated-token');
        $this->assertSame($source, ReviewSource::identity());
        $this->configureUpstream('https://example.invalid/api/%2f', 'rotated-token');
        $this->assertNotSame($source, ReviewSource::identity());
    }

    public function test_out_of_order_target_waits_but_cross_application_is_quarantined(): void
    {
        $this->configureUpstream();
        [$root, , $replacement, $accepted] = $this->fixture()['v2_page']['data']['items'];
        $replacement = array_replace($replacement, ['order_seq' => 1, 'seq' => 2]);
        $root['order_seq'] = 2;
        $cross = array_replace($replacement, [
            'order_seq' => 3, 'seq' => 2, 'event_id' => $accepted['event_id'],
            'application_ref' => '10000000-0000-4000-8000-000000000074', 'refer_id' => 'other-refer',
        ]);
        $order = $this->createTestOrder($this->createTestUser(), $this->product());
        $this->createTestCert($order, ['api_id' => '82', 'refer_id' => 'other-refer']);
        $this->createTestCert($order, ['api_id' => '82', 'refer_id' => $root['refer_id'], 'status' => 'processing']);
        Http::fake(['*/review-events?*' => Http::sequence()
            ->push($this->page([$replacement], 3, 1))
            ->push($this->page([$root, $cross], 3))]);
        $pull = app(ReviewPull::class);
        $this->assertSame('more', $pull->page($order->id, 82));
        $this->assertDatabaseHas('certum_review_inbox', ['event_id' => $replacement['event_id'], 'status' => 'waiting']);
        $this->assertSame('done', $pull->page($order->id, 82));
        $this->assertDatabaseHas('certum_review_inbox', ['event_id' => $replacement['event_id'], 'status' => 'projected']);
        $this->assertDatabaseHas('certum_review_inbox', ['event_id' => $cross['event_id'], 'status' => 'quarantined']);
        $this->assertDatabaseHas('certum_review_quarantine', ['reason' => 'invalid_target']);
    }

    public function test_bad_page_boundary_never_advances_and_later_success_keeps_warning(): void
    {
        $this->configureUpstream();
        [$event, $retracted] = $this->fixture()['v2_page']['data']['items'];
        $order = $this->createTestOrder($this->createTestUser(), $this->product());
        $this->createTestCert($order, ['api_id' => '82', 'refer_id' => $event['refer_id']]);
        Http::fake(['*/review-events?*' => Http::sequence()
            ->push($this->page([$retracted, $event], 2))
            ->push($this->page([$event, $retracted], 2))]);
        $pull = app(ReviewPull::class);
        $this->assertSame('unavailable', $pull->page($order->id, 82));
        $this->assertDatabaseMissing('certum_review_cursors', ['local_order_id' => $order->id]);
        $this->travel(31)->seconds();
        $this->assertSame('done', $pull->page($order->id, 82));
        $this->assertDatabaseHas('certum_review_cursors', ['local_order_id' => $order->id, 'after' => 2]);
        $this->assertDatabaseHas('certum_review_quarantine', ['reason' => 'invalid_page']);
    }

    #[DataProvider('transientStatuses')]
    public function test_transient_upstream_error_does_not_mark_unsupported(int $http, string $status): void
    {
        $this->configureUpstream();
        $order = $this->createTestOrder($this->createTestUser(), $this->product());
        $this->createTestCert($order, ['api_id' => '82']);
        Http::fake(['*/review-events?*' => Http::response([], $http, ['Retry-After' => '75'])]);
        $this->assertSame('unavailable', app(ReviewPull::class)->page($order->id, 82));
        $this->assertDatabaseHas('certum_review_capabilities', ['upstream_order_id' => 82, 'status' => $status]);
        if ($http === 429) {
            $this->assertDatabaseHas('certum_review_capabilities', ['upstream_order_id' => 82, 'retry_at' => '2026-11-27 00:01:15.000000']);
        }
    }

    public static function transientStatuses(): array
    {
        return [[401, 'unauthorized'], [403, 'forbidden'], [429, 'rate_limited'], [503, 'unavailable']];
    }

    public function test_cold_feed_authentication_and_dv_order_scope(): void
    {
        $this->configureUpstream();
        $user = $this->createTestUser();
        $order = $this->createTestOrder($user, $this->product());
        $this->createTestCert($order, ['api_id' => '82']);
        $dv = $this->createTestOrder($user, $this->createTestProduct(['ca' => 'Certum', 'source' => 'default']));
        $this->createTestCert($dv, ['api_id' => '83']);
        $url = '/api/v2/review-events?order_id=';
        $this->getJson($url.$order->id)->assertUnauthorized();
        $this->getJson($url.$order->id, ['Authorization' => 'Bearer invalid-fixture'])->assertUnauthorized();
        Auth::forgetGuards();
        $token = ApiToken::createToken($user->id);
        $this->getJson($url.$dv->id, ['Authorization' => 'Bearer '.$token])->assertNotFound();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_legacy_callback_vectors_and_single_post_spacing(): void
    {
        $this->configureUpstream();
        $user = $this->createTestUser();
        $order = $this->createTestOrder($user, $this->product());
        $other = $this->createTestOrder($user, $this->product());
        $cert = $this->createTestCert($order, ['api_id' => '82', 'status' => 'processing']);
        $otherCert = $this->createTestCert($other, ['api_id' => '83', 'status' => 'processing']);
        $endpoint = 'https://8.8.8.8/callback';
        Callback::create(['user_id' => $user->id, 'url' => $endpoint, 'status' => 1, 'token' => 'fixture-callback']);
        $items = [];
        for ($seq = 1; $seq <= 30; $seq++) {
            $items[] = CertumReviewPullTest::event($cert->refer_id, [
                'seq' => $seq, 'order_seq' => $seq, 'type' => 'supplement_required',
                'event_id' => sprintf('10000000-0000-4000-8000-%012d', 100 + $seq),
            ]);
        }
        $otherItem = CertumReviewPullTest::event($otherCert->refer_id, [
            'order_id' => 83, 'type' => 'supplement_required', 'application_ref' => '10000000-0000-4000-8000-000000000083',
        ]);
        $vectors = $this->fixture()['legacy_responses'];
        $count = 0;
        Http::fake([
            '*/review-events?*' => fn ($request) => Http::response(str_contains($request->url(), 'order_id=82')
                ? $this->page($items, 30) : $this->page([$otherItem], 1)),
            $endpoint => function ($request) use (&$count, $vectors) {
                $this->assertSame('POST', $request->method());
                $reply = $vectors[$count++ % count($vectors)];

                return Http::response($reply['body'], $reply['http']);
            },
        ]);
        app(ReviewPull::class)->page($order->id, 82);
        app(ReviewPull::class)->page($other->id, 83);
        $ids = DB::table('certum_review_notifications')->where('channel', 'callback')->orderBy('id')->pluck('id');
        $this->assertCount(31, $ids);
        $delivery = app(ReviewDelivery::class);
        $delivery->run($ids[0]);
        $delivery->run($ids[30]);
        foreach ($ids->slice(1, 29) as $id) {
            $this->assertSame(10, $delivery->run($id));
        }
        $this->assertSame(2, $count);
        foreach ($ids->slice(1, 29) as $id) {
            $this->travel(10)->seconds();
            $expected = $vectors[$count % count($vectors)]['expected'];
            $delivery->run($id);
            $delivery->run($id);
            $this->assertDatabaseHas('certum_review_notifications', ['id' => $id, 'status' => $expected]);
        }
        $this->assertSame(31, $count);
    }

    public function test_template_seeder_retries_only_pre_smtp_missing_template(): void
    {
        $this->configureUpstream();
        $this->seed(CertumReviewNotificationTemplateSeeder::class);
        $user = $this->createTestUser();
        $order = $this->createTestOrder($user, $this->product());
        $cert = $this->createTestCert($order, ['api_id' => '82', 'status' => 'processing']);
        NotificationTemplate::where('code', 'certum_application_rejected')->delete();
        NotificationTemplate::where('code', 'certum_review_retracted')->update(['name' => '自定义', 'status' => 0]);
        $event = CertumReviewPullTest::event($cert->refer_id);
        Http::fake(['*/review-events?*' => Http::response($this->page([$event], 1))]);
        app(ReviewPull::class)->page($order->id, 82);
        $id = DB::table('certum_review_notifications')->where('channel', 'mail')->value('id');
        $delivery = app(ReviewDelivery::class);
        $delivery->run($id);
        $this->assertDatabaseHas('certum_review_notifications', ['id' => $id, 'status' => 'waiting_template', 'notification_id' => null]);
        app(CertumReviewNotificationTemplateSeeder::class)->run();
        app(CertumReviewNotificationTemplateSeeder::class)->run();
        $this->assertDatabaseHas('notification_templates', ['code' => 'certum_review_retracted', 'name' => '自定义', 'status' => 0]);
        $mail = Mockery::mock(Email::class);
        $mail->configured = true;
        $mail->shouldReceive('isSMTP', 'isHTML', 'setSubject')->once();
        $mail->shouldReceive('addAddress')->once()->with($user->email)->andReturnTrue();
        $mail->shouldReceive('send')->once()->andReturnTrue();
        $this->instance(Email::class, $mail);
        $this->travel(16)->minutes();
        $delivery->run($id);
        $delivery->run($id);
        $this->assertDatabaseHas('certum_review_notifications', ['id' => $id, 'status' => 'acknowledged']);
    }

    public function test_fixture_callback_receipt_survives_source_rebind_and_old_cursor_moves(): void
    {
        $this->configureUpstream();
        $old = ReviewSource::identityForUrl('https://old-upstream.invalid/api/v2');
        $next = ReviewSource::identity();
        $cutoff = '2026-11-18 19:45:00.123456';
        DB::table('certum_review_sources')->insert(['source' => $old, 'connected_at' => $cutoff]);
        $order = $this->createTestOrder($this->createTestUser(), $this->product());
        $this->createTestCert($order, ['api_id' => '82']);
        Cache::forever('setting:group_name:callback', ['default' => ['token' => 'demo-callback']]);
        $sample = $this->fixture()['callbacks'][0];
        $this->post($sample['path'], $sample['form'], $sample['headers'])->assertOk()->assertExactJson($sample['response']);
        $this->post($sample['path'], $sample['form'], $sample['headers'])->assertOk()->assertExactJson($sample['response']);
        Queue::assertPushed(PullCertumReviewEvents::class, 1);
        DB::table('certum_review_hints')->where('source', $next)->update(['source' => $old]);
        $oldStream = ReviewEvent::hash([$old, $order->id, 82, null]);
        $newStream = ReviewEvent::hash([$next, $order->id, 82, null]);
        DB::table('certum_review_cursors')->insert([
            'stream' => $oldStream, 'source' => $old, 'local_order_id' => $order->id, 'upstream_order_id' => 82,
            'after' => 3, 'through' => 9,
        ]);
        $report = app(ReviewSourceRebind::class)->run($old, $next, 'fixture-admin', null, automatic: true);
        $this->assertSame('applied', $report['result']);
        $this->assertDatabaseHas('certum_review_sources', ['source' => $next, 'connected_at' => $cutoff]);
        $this->assertDatabaseHas('certum_review_cursors', ['stream' => $newStream, 'source' => $next, 'after' => 3, 'through' => 9]);
        $this->getJson($sample['lookup']['path'], $sample['lookup']['headers'])->assertOk()->assertExactJson($sample['response']);
        $this->configureUpstream('https://different.invalid/api/v2');
        $this->getJson($sample['lookup']['path'], $sample['lookup']['headers'])->assertNotFound();
    }

    public function test_empty_candidate_queue_skips_rotation_state(): void
    {
        $this->configureUpstream();
        DB::enableQueryLog();
        $this->artisan('certum:review-events-catch-up')->assertSuccessful();
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();
        $this->assertEmpty(array_filter($queries, fn ($sql) => str_contains($sql, 'certum_review_cursors')));
        Queue::assertNothingPushed();
    }

    public function test_periodic_budget_rotates_into_earlier_orders_without_get(): void
    {
        $this->configureUpstream();
        $user = $this->createTestUser();
        $product = $this->product();
        $csr = $this->generateTestCsr();
        $certIds = [];
        for ($number = 1; $number <= 105; $number++) {
            $order = $this->createTestOrder($user, $product);
            $cert = $this->createTestCert($order, ['api_id' => (string) $number, 'csr' => $csr, 'status' => 'archived']);
            $certIds[] = $cert->id;
            Cert::whereKey($cert->id)->update(['updated_at' => '2025-01-01 00:00:00']);
        }
        $this->artisan('certum:review-events-catch-up')->assertSuccessful();
        Queue::assertPushed(PullCertumReviewEvents::class, 100);
        Queue::assertNotPushed(PullCertumReviewEvents::class, fn ($job) => $job->upstreamOrderId === 105);
        $this->travel(5)->minutes();
        $this->artisan('certum:review-events-catch-up')->assertSuccessful();
        Queue::assertPushed(PullCertumReviewEvents::class, 105);
        Queue::assertPushed(PullCertumReviewEvents::class, fn ($job) => $job->upstreamOrderId === 105);
        // 前一百张证书共用同一上游单号，检查预算用完也要前进。
        Cert::whereKey(array_slice($certIds, 0, 100))->update(['api_id' => '1']);
        DB::enableQueryLog();
        $this->artisan('certum:review-events-catch-up')->assertSuccessful();
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();
        $this->assertEmpty(array_filter($queries, fn ($sql) => str_starts_with($sql, 'select * from `certum_review_capabilities`')));
        $this->assertEquals($certIds[99], DB::table('certum_review_cursors')
            ->where('stream', ReviewEvent::hash(['periodic', ReviewSource::identity()]))->value('after'));
        $this->travel(5)->minutes();
        Queue::fake();
        ReviewCapability::fail(ReviewSource::identity(), 104, 'unsupported', null);
        $this->artisan('certum:review-events-catch-up')->assertSuccessful();
        Queue::assertPushed(PullCertumReviewEvents::class, fn ($job) => $job->upstreamOrderId === 105);
        Queue::assertNotPushed(PullCertumReviewEvents::class, fn ($job) => $job->upstreamOrderId === 104);
        Http::assertNothingSent();
    }

    public function test_explicit_rebind_is_atomic_and_unchanged_on_repeat(): void
    {
        $this->configureUpstream();
        $old = ReviewSource::identity();
        $url = 'https://moved.invalid/api/v2';
        $next = ReviewSource::identityForUrl($url);
        $order = $this->createTestOrder($this->createTestUser(), $this->product());
        $cert = $this->createTestCert($order, ['api_id' => '82', 'status' => 'processing']);
        $event = CertumReviewPullTest::event($cert->refer_id);
        Http::fake(['*/review-events?*' => Http::response($this->page([$event], 1))]);
        app(ReviewPull::class)->page($order->id, 82);
        $service = app(ReviewSourceRebind::class);
        $report = $service->run($old, $next, 'fixture-admin', null);
        $this->assertSame('dry_run', $report['result']);
        DB::table('certum_review_capabilities')->insert(['source' => $next, 'upstream_order_id' => 82, 'status' => 'supported']);
        $this->assertSame('target_conflict', $service->run($old, $next, 'fixture-admin', $report['fingerprint'])['result']);
        $this->assertDatabaseHas('certum_review_bindings', ['source' => $old, 'local_cert_id' => $cert->id]);
        DB::table('certum_review_capabilities')->where('source', $next)->delete();
        $options = ['--from' => $old, '--to-url' => $url, '--apply' => true,
            '--actor' => 'fixture-admin', '--confirm' => $report['fingerprint']];
        $this->artisan('certum:review-source-rebind', $options)->assertSuccessful();
        $this->artisan('certum:review-source-rebind', $options)->assertSuccessful();
        $this->assertDatabaseHas('certum_review_bindings', ['source' => $next, 'local_cert_id' => $cert->id]);
        $this->assertDatabaseHas('certum_review_source_changes', ['actor' => 'fixture-admin', 'result' => 'applied', 'old_source' => $old]);
        $this->assertDatabaseCount('certum_review_notifications', 2);
    }

    public function test_repair_of_merged_mail_position_cannot_clear_legacy_quarantine(): void
    {
        $this->configureUpstream();
        $order = $this->createTestOrder($this->createTestUser(), $this->product());
        $cert = $this->createTestCert($order, ['api_id' => '82']);
        $event = CertumReviewPullTest::event($cert->refer_id);
        $mail = array_replace($event, ['type' => 'verification_passed', 'prior_legacy_seq' => 0, 'event_id' => (string) Str::uuid()]);
        $bad = array_replace($event, ['type' => 'unknown']);
        $merged = $this->page([$mail], 1);
        $merged['data']['review_stream'] = 2;
        $repaired = $this->page([$mail, array_replace($event, ['order_seq' => 2, 'legacy_order_seq' => 1])], 2);
        $repaired['data']['review_stream'] = 2;
        Http::fake(['*/review-events?*' => Http::sequence()->push($this->page([$bad], 1))->push($merged)->push($repaired)]);
        $pull = app(ReviewPull::class);
        $this->assertSame('done', $pull->page($order->id, 82));
        $window = ['2000-01-01', '2099-01-01'];
        $this->assertSame('done', $pull->page($order->id, 82, $window, repair: true));
        $this->assertDatabaseHas('certum_review_quarantine', ['review_stream' => 1, 'resolved_at' => null]);
        $this->assertSame('done', $pull->page($order->id, 82, $window, repair: true));
        $this->assertDatabaseMissing('certum_review_quarantine', ['review_stream' => 1, 'resolved_at' => null]);
        $this->assertDatabaseCount('certum_review_inbox', 2);
    }

    public function test_historical_repair_corrects_bad_item_without_lowering_live_cursor(): void
    {
        $this->configureUpstream();
        $order = $this->createTestOrder($this->createTestUser(), $this->product());
        $cert = $this->createTestCert($order, ['api_id' => '82', 'status' => 'processing']);
        $event = CertumReviewPullTest::event($cert->refer_id, [
            'type' => 'supplement_required', 'observed_at' => '2026-11-20T01:01:00.123456Z', 'recorded_at' => '2026-11-20T01:01:01.123456Z',
        ]);
        $bad = array_replace($event, ['type' => 'future_invalid']);
        Http::fake(['*/review-events?*' => Http::sequence()->push($this->page([$bad], 1))->push($this->page([$event], 1))]);
        $pull = app(ReviewPull::class);
        $this->assertSame('done', $pull->page($order->id, 82));
        $this->artisan('certum:review-events-catch-up', ['--historical' => true, '--repair-order' => (string) $order->id,
            '--from' => '2026-11-20T00:00:00Z', '--until' => '2026-11-21T00:00:00Z'])->assertSuccessful();
        $this->assertDatabaseHas('certum_review_inbox', ['event_id' => $event['event_id'], 'status' => 'projected', 'notify' => false]);
        $this->assertDatabaseHas('certum_review_cursors', ['local_order_id' => $order->id, 'after' => 1]);
        $this->assertDatabaseMissing('certum_review_quarantine', ['reason' => 'invalid_item', 'resolved_at' => null]);
        $this->assertDatabaseCount('certum_review_notifications', 0);
        Queue::assertNothingPushed();
    }

    public function test_changed_root_body_is_quarantined_and_safe_multi_item_text_survives(): void
    {
        $this->configureUpstream();
        $user = $this->createTestUser();
        $order = $this->createTestOrder($user, $this->product());
        $cert = $this->createTestCert($order, ['api_id' => '82', 'status' => 'processing']);
        $text = '请补交地址证明、身份证明。';
        $first = CertumReviewPullTest::event($cert->refer_id, ['type' => 'supplement_required', 'customer_text' => $text]);
        $conflict = array_replace($first, ['order_seq' => 2, 'customer_text' => '内部材料判断']);
        Http::fake(['*/review-events?*' => Http::sequence()->push($this->page([$first], 1))->push($this->page([$conflict], 2))]);
        $pull = app(ReviewPull::class);
        $this->assertSame('done', $pull->page($order->id, 82));
        $token = ApiToken::createToken($user->id);
        $url = '/api/v2/review-events?order_id='.$order->id;
        $headers = ['Authorization' => 'Bearer '.$token];
        $this->getJson($url, $headers)->assertOk()->assertJsonPath('data.items.0.customer_text', $text);
        $this->assertSame('done', $pull->page($order->id, 82));
        $this->assertDatabaseHas('certum_review_quarantine', ['reason' => 'root_body_conflict']);
        $this->getJson($url, $headers)->assertOk()->assertJsonCount(0, 'data.items');
        $id = DB::table('certum_review_notifications')->where('channel', 'mail')->value('id');
        app(ReviewDelivery::class)->run($id);
        $this->assertDatabaseHas('certum_review_notifications', ['id' => $id, 'status' => 'skipped_inactive']);
    }

    public function test_new_slot_cutoff_waits_for_first_verified_page_after_upgrade(): void
    {
        $this->configureUpstream();
        DB::table('certum_review_sources')->delete();
        $this->assertDatabaseCount('certum_review_sources', 0);
        $order = $this->createTestOrder($this->createTestUser(), $this->product());
        $cert = $this->createTestCert($order, ['api_id' => '82', 'status' => 'processing']);
        $event = CertumReviewPullTest::event($cert->refer_id);
        Http::fake(['*/review-events?*' => Http::sequence()->pushStatus(404)->push($this->page([$event], 1))]);
        $pull = app(ReviewPull::class);
        $this->assertSame('unsupported', $pull->page($order->id, 82));
        $this->travel(5)->minutes();
        $this->assertSame('done', $pull->page($order->id, 82));
        $this->assertDatabaseHas('certum_review_inbox', ['event_id' => $event['event_id'], 'notify' => false]);
        $this->assertDatabaseCount('certum_review_notifications', 0);
    }

    #[DataProvider('legacyRejections')]
    public function test_legacy_rejection_waits_and_resumes_without_replaying_notifications(array $body, string $status): void
    {
        $this->configureUpstream();
        $order = $this->createTestOrder($this->createTestUser(), $this->product());
        $cert = $this->createTestCert($order, ['api_id' => '82', 'status' => 'processing']);
        $first = CertumReviewPullTest::event($cert->refer_id, ['type' => 'supplement_required']);
        $next = array_replace($first, ['order_seq' => 2, 'seq' => 2, 'event_id' => '10000000-0000-4000-8000-000000000009']);
        Http::fake(['*/review-events?*' => Http::sequence()
            ->push($this->page([$first], 1))
            ->push($body)
            ->push($this->page([$next], 2))
            ->push($this->page([], 2))]);

        $pull = app(ReviewPull::class);
        $this->assertSame('done', $pull->page($order->id, 82));
        $this->assertSame('unavailable', $pull->page($order->id, 82));
        $this->assertDatabaseHas('certum_review_capabilities', ['upstream_order_id' => 82, 'status' => $status]);
        if (isset($body['errors']['retry_after'])) {
            $this->assertDatabaseHas('certum_review_capabilities', ['upstream_order_id' => 82, 'retry_at' => '2026-11-27 00:01:15.000000']);
        }
        $this->assertDatabaseHas('certum_review_cursors', ['local_order_id' => $order->id, 'after' => 1, 'through' => null]);
        $this->assertDatabaseCount('certum_review_quarantine', 0);
        $this->assertSame('unavailable', $pull->page($order->id, 82));
        Http::assertSentCount(2);
        $this->assertDatabaseCount('certum_review_notifications', 2);

        $this->travel(6)->minutes();
        $this->assertSame('done', $pull->page($order->id, 82));
        $this->assertSame('done', $pull->page($order->id, 82));
        Http::assertSent(fn ($request) => str_contains($request->url(), 'after=1'));
        $this->assertDatabaseHas('certum_review_capabilities', ['upstream_order_id' => 82, 'status' => 'supported', 'retry_at' => null]);
        $this->assertDatabaseHas('certum_review_cursors', ['local_order_id' => $order->id, 'after' => 2]);
        $this->assertDatabaseCount('certum_review_quarantine', 0);
        foreach ([$first, $next] as $event) {
            $this->assertSame(2, DB::table('certum_review_notifications')->where('event_id', $event['event_id'])->count());
        }
    }

    public static function legacyRejections(): array
    {
        return [
            'Gateway 账户停用' => [['code' => 0, 'msg' => 'User is disabled'], 'forbidden'],
            'Manager 账户停用' => [['code' => false, 'msg' => 'Account is disabled'], 'forbidden'],
            '令牌停用' => [['code' => '0', 'msg' => 'Api token is disabled'], 'forbidden'],
            '无效令牌' => [['code' => 0, 'msg' => 'Unauthorized'], 'unauthorized'],
            'IP 不允许' => [['code' => false, 'msg' => 'IP is not allowed'], 'forbidden'],
            '结构化限流' => [['code' => 0, 'msg' => '自定义限流文案', 'errors' => ['error_code' => ApiErrorCode::RATE_LIMITED, 'retry_after' => 75]], 'rate_limited'],
            '早期令牌限流' => [['code' => '0', 'msg' => 'Token rate limit exceeded'], 'rate_limited'],
            '早期 IP 限流' => [['code' => 0.0, 'msg' => 'IP rate limit exceeded'], 'rate_limited'],
            '未知拒绝' => [['code' => '0', 'msg' => 'Upstream access rejected'], 'upstream_rejected'],
        ];
    }

    public function test_repeated_detach_uses_distinct_archives_and_rejects_stale_fingerprints(): void
    {
        $url = 'https://upstream.invalid/api/v2';
        $this->configureUpstream($url);
        $source = ReviewSource::identity();
        $service = app(ReviewSourceRebind::class);
        $order = $this->createTestOrder($this->createTestUser(), $this->product());
        $cert = $this->createTestCert($order, ['api_id' => '82', 'status' => 'processing']);
        $first = CertumReviewPullTest::event($cert->refer_id);
        $nextOrder = $this->createTestOrder($this->createTestUser(), $this->product());
        $nextCert = $this->createTestCert($nextOrder, ['api_id' => '82', 'status' => 'processing']);
        $next = CertumReviewPullTest::event($nextCert->refer_id, [
            'event_id' => '10000000-0000-4000-8000-000000000010',
            'application_ref' => '30000000-0000-4000-8000-000000000010',
        ]);
        Http::fake(['*/review-events?*' => Http::sequence()->push($this->page([$first], 1))->push($this->page([$next], 1))]);
        $pull = app(ReviewPull::class);
        $this->assertSame('done', $pull->page($order->id, 82));

        $windowStream = ReviewEvent::hash([$source, $order->id, 82, ['2026-11-20', '2026-11-21']]);
        DB::table('certum_review_cursors')->insert([
            'stream' => $windowStream, 'source' => $source, 'local_order_id' => $order->id,
            'upstream_order_id' => 82, 'after' => 17,
        ]);

        $firstReport = $service->run($source, $source, 'fixture-admin', null, detach: true);
        $options = ['--from' => $source, '--to-url' => $url, '--apply' => true, '--detach' => true, '--actor' => 'fixture-admin'];
        $this->assertSame('dry_run', $firstReport['result']);
        $this->artisan('certum:review-source-rebind', $options + ['--confirm' => $firstReport['fingerprint']])->assertSuccessful();
        $archiveA = DB::table('certum_review_source_changes')->where('result', 'applied')->value('new_source');
        $this->assertDatabaseHas('certum_review_bindings', ['source' => $archiveA, 'local_cert_id' => $cert->id]);
        $this->assertDatabaseMissing('certum_review_bindings', ['source' => $source]);
        $this->assertDatabaseMissing('certum_review_cursors', ['stream' => $windowStream]);
        $this->assertDatabaseHas('certum_review_cursors', ['source' => $archiveA, 'after' => 17]);

        $this->configureUpstream($url, 'other-account');
        $this->assertSame('done', $pull->page($nextOrder->id, 82));
        $this->assertDatabaseHas('certum_review_bindings', ['source' => $source, 'local_cert_id' => $nextCert->id]);
        $reportB = $service->run($source, $source, 'fixture-admin', null, detach: true);
        $this->assertNotSame($firstReport['fingerprint'], $reportB['fingerprint']);
        $this->artisan('certum:review-source-rebind', $options + ['--confirm' => $firstReport['fingerprint']])->assertFailed();
        $this->assertDatabaseHas('certum_review_cursors', ['source' => $source, 'local_order_id' => $nextOrder->id, 'after' => 1]);
        $this->artisan('certum:review-source-rebind', $options + ['--confirm' => $reportB['fingerprint']])->assertSuccessful();
        $archiveB = DB::table('certum_review_source_changes')->where('result', 'applied')->orderByDesc('id')->value('new_source');
        $this->assertNotSame($archiveA, $archiveB);
        $this->assertDatabaseHas('certum_review_cursors', ['source' => $archiveA, 'after' => 1]);
        $this->assertDatabaseHas('certum_review_cursors', ['source' => $archiveB, 'local_order_id' => $nextOrder->id, 'after' => 1]);
        $this->assertDatabaseHas('certum_review_bindings', ['source' => $archiveA, 'local_cert_id' => $cert->id]);
        $this->assertDatabaseHas('certum_review_bindings', ['source' => $archiveB, 'local_cert_id' => $nextCert->id]);
        $this->assertDatabaseCount('certum_review_notifications', 4);
    }

    public function test_review_jobs_deduplicate_via_runtime_store_for_one_hour_when_unprocessed(): void
    {
        $this->configureUpstream();
        $source = ReviewSource::identity();
        $order = $this->createTestOrder($this->createTestUser(), $this->product());

        $pull = new PullCertumReviewEvents($order->id, 82, $source);
        $this->assertSame(3600, $pull->uniqueFor);
        $this->assertSame(Cache::store('runtime'), $pull->uniqueVia());

        PullCertumReviewEvents::probe($order->id, 82, $source);
        $this->travel(5)->minutes();
        PullCertumReviewEvents::probe($order->id, 82, $source);
        Queue::assertPushed(PullCertumReviewEvents::class, 1);

        $this->travel(56)->minutes();
        PullCertumReviewEvents::probe($order->id, 82, $source);
        Queue::assertPushed(PullCertumReviewEvents::class, 2);

        $delivery = new DeliverCertumReviewEvent(42);
        $this->assertSame(3600, $delivery->uniqueFor);
        $this->assertSame('42', $delivery->uniqueId());
        $this->assertSame(Cache::store('runtime'), $delivery->uniqueVia());

        DeliverCertumReviewEvent::dispatch(42)->onQueue(config('queue.names.notifications'));
        $this->travel(5)->minutes();
        DeliverCertumReviewEvent::dispatch(42)->onQueue(config('queue.names.notifications'));
        Queue::assertPushed(DeliverCertumReviewEvent::class, 1);
    }

    public function test_catch_up_skips_dispatch_when_ready_queue_depth_reaches_limit(): void
    {
        $this->configureUpstream();
        config(['queue.default' => 'database']);

        $order = $this->createTestOrder($this->createTestUser(), $this->product());
        $this->createTestCert($order, ['api_id' => '82', 'status' => 'processing']);

        DB::table('certum_review_notifications')->insert([
            'inbox_id' => 1,
            'origin_id' => '10000000-0000-4000-8000-000000000001',
            'event_id' => '20000000-0000-4000-8000-000000000001',
            'user_id' => $order->user_id,
            'channel' => 'mail',
            'status' => 'pending',
            'delivery_key' => hash('sha256', 'backpressure-delivery'),
            'created_at' => '2026-11-26 00:00:00.000000',
        ]);

        $now = now()->timestamp;
        $tasksQueue = (string) config('queue.names.tasks', 'tasks');
        $notificationsQueue = (string) config('queue.names.notifications', 'notifications');

        // 未来延时任务不应触发误判背压
        $futureRows = [];
        for ($i = 0; $i < 205; $i++) {
            $futureRows[] = [
                'queue' => $tasksQueue,
                'payload' => '{}',
                'attempts' => 0,
                'reserved_at' => null,
                'available_at' => $now + 3600,
                'created_at' => $now,
            ];
        }
        DB::table('jobs')->insert($futureRows);

        $this->artisan('certum:review-events-catch-up')->assertSuccessful();
        Queue::assertPushed(PullCertumReviewEvents::class, 1);
        Queue::assertPushed(DeliverCertumReviewEvent::class, 1);

        // 切换到真实就绪积压 >= 200：跳过派发且不推进游标
        DB::table('jobs')->delete();
        DB::table('certum_review_cursors')->delete();
        $this->travel(61)->minutes();
        Queue::fake();

        $readyRows = [];
        for ($i = 0; $i < 200; $i++) {
            $readyRows[] = [
                'queue' => $tasksQueue,
                'payload' => '{}',
                'attempts' => 0,
                'reserved_at' => null,
                'available_at' => $now,
                'created_at' => $now,
            ];
            $readyRows[] = [
                'queue' => $notificationsQueue,
                'payload' => '{}',
                'attempts' => 0,
                'reserved_at' => null,
                'available_at' => $now,
                'created_at' => $now,
            ];
        }
        DB::table('jobs')->insert($readyRows);

        $this->artisan('certum:review-events-catch-up')->assertSuccessful();
        Queue::assertNotPushed(PullCertumReviewEvents::class);
        Queue::assertNotPushed(DeliverCertumReviewEvent::class);
        $this->assertDatabaseCount('certum_review_cursors', 0);
    }

    private function page(array $items, int $through, ?int $next = null): array
    {
        return ['code' => 1, 'data' => [
            'through' => $through, 'next_after' => $next ?? $through, 'has_more' => $next !== null, 'items' => $items,
        ]];
    }

    private function configureUpstream(string $url = 'https://upstream.invalid/api/v2', string $token = 'fixture-token'): void
    {
        $this->travelTo(now('UTC')->parse('2026-11-27T00:00:00Z'));
        Cache::forever('setting:group_name:ca', ['url' => $url, 'token' => $token]);
        ReviewState::connectedAt(ReviewSource::identity(), '2026-11-19 00:00:00.000000');
        Http::preventStrayRequests();
        Queue::fake();
    }

    private function product(): Product
    {
        return $this->createTestProduct(['ca' => 'Certum', 'source' => 'default', 'validation_type' => 'ov', 'product_type' => 'ssl']);
    }

    private function fixture(): array
    {
        return json_decode(file_get_contents(base_path('tests/Fixtures/Certum/review-events-r2.json')), true, flags: JSON_THROW_ON_ERROR);
    }
}
