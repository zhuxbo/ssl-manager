<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Models\ApiToken;
use App\Models\Callback;
use App\Models\Notification;
use App\Models\NotificationTemplate;
use App\Models\Order;
use App\Services\Notification\Builders\CertumReviewNotificationBuilder;
use App\Services\Order\Document\ReviewDelivery;
use App\Services\Order\Document\ReviewEvent;
use App\Services\Order\Document\ReviewInbox;
use App\Services\Order\Document\ReviewMailReader;
use App\Services\Order\Document\ReviewPage;
use App\Services\Order\Document\ReviewPull;
use App\Services\Order\Document\ReviewSource;
use App\Services\Order\Document\ReviewState;
use App\Utils\Email;
use Database\Seeders\CertumReviewNotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LegacyReviewConsumer;
use Tests\Support\LegacyReviewRecovery;
use Tests\TestCase;
use Tests\Traits\ActsAsUser;
use Tests\Traits\CreatesTestData;

class CertumReviewMailNoticeTest extends TestCase
{
    use ActsAsUser, CreatesTestData, RefreshDatabase;

    public static function notices(): array
    {
        return [
            'validation email' => [[
                'validation_email_sent',
                'certum_validation_email_sent',
                '证书验证邮件已发送',
                'Certum 已发送验证邮件，请查收并直接回复该邮件完成验证。',
            ]],
            'verification passed' => [[
                'verification_passed',
                'certum_verification_passed',
                '证书验证已通过',
                'Certum 已完成验证，证书即将签发。',
            ]],
        ];
    }

    #[DataProvider('notices')]
    public function test_wire_notice_uses_clean_text_and_cannot_target_another_event(array $notice): void
    {
        [$type, , , $fallback] = $notice;
        $event = CertumReviewPullTest::event('test-ref', [
            'type' => $type,
            'customer_text' => "  Certum\x07  通知\t<someone@example.com>\u{202E}\r\n\n   请查收。 ",
        ]);
        $parsed = ReviewEvent::fromWire($event, 82);
        ksort($event);
        ksort($parsed);
        $this->assertSame($event, $parsed);
        $this->assertSame("Certum 通知 ＜someone@example.com＞\n请查收。", ReviewEvent::safeText($event));
        foreach ([null, '', " \t\n\x07\u{3000}\u{202E} "] as $empty) {
            $this->assertSame($fallback, ReviewEvent::safeText([...$event, 'customer_text' => $empty]));
        }

        $this->expectException(ValidationException::class);
        ReviewEvent::fromWire([...$event, 'target_event_id' => (string) Str::uuid()], 82);
    }

    #[DataProvider('notices')]
    public function test_notice_delivery_depends_on_latest_certificate_and_later_events_in_same_application(array $notice): void
    {
        [$type] = $notice;
        Cache::forever('setting:group_name:ca', ['url' => 'https://upstream.example/api/v2', 'token' => 'example-test-token']);
        $order = $this->createTestOrder($this->createTestUser(), $this->createTestProduct());
        $cert = $this->createTestCert($order, ['status' => 'processing']);
        $event = CertumReviewPullTest::event('test-ref', ['type' => $type, 'seq' => 2, 'order_seq' => 2, 'prior_legacy_seq' => 2]);
        $row = (object) [
            'source' => ReviewSource::identity(), 'status' => 'projected', 'notify' => true,
            'local_cert_id' => $cert->id, 'origin_id' => $event['origin_id'],
            'application_ref' => $event['application_ref'], 'event_id' => $event['event_id'], 'seq' => $event['seq'],
        ];

        $this->assertTrue(ReviewEvent::shouldNotify($order, $row, $event));
        $cert->update(['status' => 'approving']);
        $this->assertTrue(ReviewEvent::shouldNotify($order, $row, $event));
        $cert->update(['status' => 'active']);
        $this->assertFalse(ReviewEvent::shouldNotify($order, $row, $event));
        $cert->update(['status' => 'processing']);

        $latest = $this->createTestCert($order, ['status' => 'processing', 'last_cert_id' => $cert->id]);
        $this->assertFalse(ReviewEvent::shouldNotify($order, $row, $event));
        $order->update(['latest_cert_id' => $cert->id]);

        $this->assertFalse(ReviewEvent::shouldNotify($order, (object) [...(array) $row, 'notify' => false], $event));
        $this->assertFalse(ReviewEvent::shouldNotify($order, (object) [...(array) $row, 'status' => 'waiting'], $event));
        $this->assertFalse(ReviewEvent::shouldNotify($order, (object) [...(array) $row, 'source' => str_repeat('f', 64)], $event));
        $this->assertFalse(ReviewEvent::shouldNotify($order, $row, [...$event, 'historical' => true]));

        $insertLater = fn (string $laterType, int $seq, array $overrides = []) => DB::table('certum_review_inbox')->insertGetId([
            'source' => $row->source, 'status' => 'projected', 'notify' => true,
            'local_order_id' => $order->id, 'local_cert_id' => $cert->id, 'upstream_order_id' => 82,
            'origin_id' => $row->origin_id, 'application_ref' => $row->application_ref,
            'event_id' => (string) Str::uuid(), 'seq' => $seq, 'payload_sha256' => str_repeat('a', 64),
            'payload' => json_encode(['type' => $laterType, 'order_seq' => $seq], JSON_THROW_ON_ERROR), 'received_at' => now('UTC'),
            ...$overrides,
        ]);

        $insertLater('rejected', 1);
        $insertLater('rejected', 3, ['application_ref' => (string) Str::uuid()]);
        $insertLater('rejected', 4, ['origin_id' => (string) Str::uuid()]);
        $insertLater('rejected', 5, ['local_cert_id' => $latest->id]);
        $insertLater('rejected', 6, ['status' => 'waiting']);
        $this->assertTrue(ReviewEvent::shouldNotify($order, $row, $event));

        if ($type === 'validation_email_sent') {
            $anotherEmail = $insertLater('validation_email_sent', 7);
            $this->assertTrue(ReviewEvent::shouldNotify($order, $row, $event));
            DB::table('certum_review_inbox')->where('id', $anotherEmail)->delete();
            $insertLater('verification_passed', 3, ['application_ref' => (string) Str::uuid()]);
            $this->assertTrue(ReviewEvent::shouldNotify($order, $row, $event));
            $insertLater('verification_passed', 4, ['source' => str_repeat('f', 64)]);
            $this->assertTrue(ReviewEvent::shouldNotify($order, $row, $event));
            $passed = $insertLater('verification_passed', 7);
            $this->assertFalse(ReviewEvent::shouldNotify($order, $row, $event));
            DB::table('certum_review_inbox')->where('id', $passed)->delete();
        }

        $insertLater('rejected', 8);
        $this->assertFalse(ReviewEvent::shouldNotify($order, $row, $event));
    }

    #[DataProvider('notices')]
    public function test_template_migration_installs_default_and_preserves_customizations(array $notice): void
    {
        [$type, $code, $name] = $notice;
        $this->assertSame($code, CertumReviewNotificationBuilder::template($type));
        $migration = require database_path('migrations/2026_12_01_000001_install_certum_review_mail_notice_templates.php');

        NotificationTemplate::where('code', $code)->delete();
        $migration->up();
        $template = NotificationTemplate::where('code', $code)->firstOrFail();
        $this->assertSame($name, $template->name);
        $this->assertSame(1, $template->status);
        $this->assertSame(['order_id', 'review_action', 'detail_url'], $template->variables);
        $html = $template->render([
            'order_id' => '82',
            'review_action' => 'Certum 审核进度',
            'detail_url' => '/order/details/82',
        ]);
        $this->assertStringContainsString('<p>订单 82</p>', $html);
        $this->assertStringContainsString('<p>Certum 审核进度</p>', $html);
        $this->assertStringContainsString('<a href="/order/details/82">查看订单详情</a>', $html);

        $template->update(['name' => '自定义标题', 'content' => '<p>自定义正文</p>', 'status' => 0]);
        $migration->up();
        $template->refresh();
        $this->assertSame('自定义标题', $template->name);
        $this->assertSame('<p>自定义正文</p>', $template->content);
        $this->assertSame(0, $template->status);
    }

    #[DataProvider('notices')]
    public function test_template_rollback_removes_only_unmodified_defaults(array $notice): void
    {
        // 补件、拒绝、撤回三套模板由 Seeder 安装，先装好才能验证回滚不碰它们。
        $this->seed(CertumReviewNotificationTemplateSeeder::class);
        [, $code] = $notice;
        $otherCode = $code === 'certum_validation_email_sent' ? 'certum_verification_passed' : 'certum_validation_email_sent';
        $migration = require database_path('migrations/2026_12_01_000001_install_certum_review_mail_notice_templates.php');
        $migration->up();
        $template = NotificationTemplate::where('code', $code)->firstOrFail();
        $original = $template->getAttributes();
        $legacyIds = NotificationTemplate::whereIn('code', [
            'certum_materials_required', 'certum_application_rejected', 'certum_review_retracted',
        ])->pluck('id');
        $this->assertCount(3, $legacyIds);

        foreach ([
            ['content' => $template->content.' '],
            ['code' => strtoupper($code)],
            ['name' => '自定义标题'],
            ['status' => 0],
            ['variables' => ['order_id']],
            ['example' => '<p>自定义示例</p>'],
        ] as $customization) {
            $template->update($customization);
            $migration->down();

            $this->assertDatabaseMissing('notification_templates', ['code' => $otherCode]);
            $this->assertSame($customization, $template->refresh()->only(array_keys($customization)));
            $this->assertSame(3, NotificationTemplate::whereKey($legacyIds)->count());

            DB::table('notification_templates')->where('id', $template->id)->update($original);
            $template->refresh();
            $migration->up();
        }

        $migration->down();
        $this->assertDatabaseMissing('notification_templates', ['code' => $code]);
        $this->assertDatabaseMissing('notification_templates', ['code' => $otherCode]);
    }

    #[DataProvider('notices')]
    public function test_template_rollback_preserves_default_referenced_by_a_notification(array $notice): void
    {
        [, $code] = $notice;
        $otherCode = $code === 'certum_validation_email_sent' ? 'certum_verification_passed' : 'certum_validation_email_sent';
        $migration = require database_path('migrations/2026_12_01_000001_install_certum_review_mail_notice_templates.php');
        $migration->up();
        $template = NotificationTemplate::where('code', $code)->firstOrFail();
        $notification = Notification::factory()->sent()->create(['template_id' => $template->id]);

        $migration->down();

        $this->assertDatabaseHas('notification_templates', ['id' => $template->id, 'code' => $code]);
        $this->assertDatabaseHas('notifications', ['id' => $notification->id, 'template_id' => $template->id]);
        $this->assertDatabaseMissing('notification_templates', ['code' => $otherCode]);
    }

    public function test_earlier_verification_pass_suppresses_email_reminder_in_outbox_delivery_and_feed(): void
    {
        $order = $this->createReviewApplication();
        $passed = $this->reviewEvent($order, 'verification_passed', 1);
        $email = $this->reviewEvent($order, 'validation_email_sent', 2);
        $this->fakeReviewPages([$passed, $email]);
        $this->assertSame('done', app(ReviewPull::class)->page($order->id, 82));

        $this->getJson('/api/v2/review-events?review_stream=2&order_id='.$order->id, [
            'Authorization' => 'Bearer '.ApiToken::createToken($order->user_id),
        ])->assertOk()->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.0.notify', true)
            ->assertJsonPath('data.items.1.event_id', $email['event_id'])
            ->assertJsonPath('data.items.1.notify', false);
        $this->assertDatabaseMissing('certum_review_notifications', ['event_id' => $email['event_id']]);

        // 模拟升级前已经入队的邮件，验证认领时仍会抑制。
        $id = DB::table('certum_review_notifications')->insertGetId([
            'inbox_id' => DB::table('certum_review_inbox')->where('event_id', $email['event_id'])->value('id'),
            'origin_id' => $email['origin_id'],
            'event_id' => $email['event_id'],
            'user_id' => $order->user_id,
            'channel' => 'mail',
            'destination_id' => $order->user_id,
            'destination_sha256' => hash('sha256', $order->user->email),
            'delivery_key' => str_repeat('a', 64),
            'status' => 'pending',
            'created_at' => now('UTC'),
        ]);
        app(ReviewDelivery::class)->run($id);
        $this->assertDatabaseHas('certum_review_notifications', [
            'id' => $id, 'status' => 'skipped_inactive', 'notification_id' => null,
        ]);
    }

    #[DataProvider('notices')]
    public function test_legacy_preferences_allow_notice_and_retraction_target_is_quarantined(array $notice): void
    {
        [$type, $code, $name, $text] = $notice;
        $order = $this->createReviewApplication();
        $order->user->update(['notification_settings' => ['mail' => ['certum_materials_required' => false]]]);
        $original = $this->reviewEvent($order, $type, 1);
        $retraction = $this->reviewEvent($order, 'retracted', 2, ['target_event_id' => $original['event_id']]);
        $this->fakeReviewPages([$original], [$retraction]);
        $pull = app(ReviewPull::class);
        $delivery = app(ReviewDelivery::class);

        $mail = Mockery::mock(Email::class);
        $mail->configured = true;
        $mail->shouldReceive('isSMTP')->once();
        $mail->shouldReceive('isHTML')->once();
        $mail->shouldReceive('addAddress')->once()->with($order->user->email)->andReturnTrue();
        $mail->shouldReceive('setSubject')->once()->with($name);
        $mail->shouldReceive('send')->once()->andReturnTrue();
        $this->instance(Email::class, $mail);

        $this->assertSame('done', $pull->page($order->id, 82));
        $originalMail = $this->mailDelivery($original['event_id']);
        $delivery->run($originalMail->id);
        $this->assertStringContainsString($text, $mail->Body);
        $this->assertDatabaseHas('certum_review_notifications', ['id' => $originalMail->id, 'status' => 'acknowledged']);
        $this->assertSame($code, Notification::findOrFail($this->mailDelivery($original['event_id'])->notification_id)->template->code);

        $this->assertSame('done', $pull->page($order->id, 82));
        $this->assertNull($this->mailDelivery($retraction['event_id']));
        $this->assertDatabaseHas('certum_review_inbox', ['event_id' => $retraction['event_id'], 'status' => 'quarantined']);
        $this->assertSame(1, $order->user->notifications()->count());
    }

    #[DataProvider('notices')]
    public function test_supplement_resolution_targeting_a_notice_is_quarantined(array $notice): void
    {
        [$type] = $notice;
        $order = $this->createReviewApplication();
        $original = $this->reviewEvent($order, $type, 1);
        $resolution = $this->reviewEvent($order, 'supplement_resolved', 2, ['target_event_id' => $original['event_id']]);
        $this->fakeReviewPages([$original, $resolution]);
        $this->assertSame('done', app(ReviewPull::class)->page($order->id, 82));

        $this->assertDatabaseHas('certum_review_quarantine', [
            'local_order_id' => $order->id, 'upstream_order_seq' => 2, 'reason' => 'invalid_target',
        ]);
        $this->assertDatabaseHas('certum_review_inbox', [
            'event_id' => $resolution['event_id'], 'status' => 'quarantined', 'notify' => false,
        ]);
        $this->assertDatabaseMissing('certum_review_notifications', ['event_id' => $resolution['event_id']]);
        $this->actingAsUser($order->user)->getJson('/api/order/certum-review-timeline/'.$order->id)
            ->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.event_id', $original['event_id'])
            ->assertJsonPath('data.items.0.state', null);
    }

    #[DataProvider('notices')]
    public function test_disabled_template_skips_delivery_without_smtp(array $notice): void
    {
        [$type, $code] = $notice;
        $order = $this->createReviewApplication();
        NotificationTemplate::where('code', $code)->firstOrFail()->update(['status' => 0]);
        $event = $this->reviewEvent($order, $type, 1);
        $this->fakeReviewPages([$event]);
        $this->assertSame('done', app(ReviewPull::class)->page($order->id, 82));

        $this->mock(Email::class)->shouldNotReceive('send');
        $id = $this->mailDelivery($event['event_id'])->id;
        $delivery = app(ReviewDelivery::class);
        $delivery->run($id);
        NotificationTemplate::where('code', $code)->firstOrFail()->update(['status' => 1]);
        $delivery->run($id);
        $this->assertDatabaseHas('certum_review_notifications', [
            'id' => $id, 'status' => 'skipped_template_disabled', 'notification_id' => null, 'next_check_at' => null,
        ]);
        $this->assertSame(0, $order->user->notifications()->count());
    }

    #[DataProvider('notices')]
    public function test_missing_template_waits_and_delivers_once_after_installation(array $notice): void
    {
        [$type, $code, $name, $text] = $notice;
        $order = $this->createReviewApplication();
        NotificationTemplate::where('code', $code)->firstOrFail()->delete();
        $event = $this->reviewEvent($order, $type, 1);
        $this->fakeReviewPages([$event]);
        $this->assertSame('done', app(ReviewPull::class)->page($order->id, 82));

        $mail = Mockery::mock(Email::class);
        $mail->configured = true;
        $mail->shouldReceive('isSMTP')->once();
        $mail->shouldReceive('isHTML')->once();
        $mail->shouldReceive('addAddress')->once()->with($order->user->email)->andReturnTrue();
        $mail->shouldReceive('setSubject')->once()->with($name);
        $mail->shouldReceive('send')->once()->andReturnTrue();
        $this->instance(Email::class, $mail);

        $id = $this->mailDelivery($event['event_id'])->id;
        $delivery = app(ReviewDelivery::class);
        $delivery->run($id);
        $this->assertDatabaseHas('certum_review_notifications', [
            'id' => $id, 'status' => 'mail_wait_template', 'notification_id' => null, 'failure_reason' => 'template_missing',
            'next_check_at' => now('UTC')->addMinutes(15)->format('Y-m-d H:i:s.u'),
        ]);

        $migration = require database_path('migrations/2026_12_01_000001_install_certum_review_mail_notice_templates.php');
        $migration->up();
        $delivery->run($id);
        $this->assertSame(0, $order->user->notifications()->count());
        $this->travel(15)->minutes();
        $this->assertNotContains($id, LegacyReviewRecovery::claimableDeliveryIds());
        $delivery->run($id);
        $delivery->run($id);
        $this->assertDatabaseHas('certum_review_notifications', [
            'id' => $id, 'status' => 'acknowledged', 'failure_reason' => null, 'next_check_at' => null,
        ]);
        $this->assertStringContainsString($text, $mail->Body);
        $this->assertSame(1, $order->user->notifications()->count());
    }

    public function test_legacy_and_declared_feeds_resume_with_contiguous_sequences(): void
    {
        $order = $this->createReviewApplication();
        Callback::create(['user_id' => $order->user_id, 'url' => 'https://8.8.8.8/callback', 'token' => 'demo', 'status' => 1]);
        $first = $this->reviewEvent($order, 'accepted', 1);
        $mail = $this->reviewEvent($order, 'verification_passed', 1, ['order_seq' => 2]);
        $last = $this->reviewEvent($order, 'supplement_required', 2, ['order_seq' => 3]);
        $resolved = $this->reviewEvent($order, 'supplement_resolved', 3, ['order_seq' => 4, 'target_event_id' => $last['event_id']]);
        $rejected = $this->reviewEvent($order, 'rejected', 4, ['order_seq' => 5]);
        $retracted = $this->reviewEvent($order, 'retracted', 5, ['order_seq' => 6, 'target_event_id' => $rejected['event_id']]);
        $this->fakeReviewPages([$first, $mail, $last, $resolved, $rejected, $retracted]);
        $this->assertSame('done', app(ReviewPull::class)->page($order->id, 82));
        Http::assertSent(fn ($request) => (string) $request['review_stream'] === '2');
        $headers = ['Authorization' => 'Bearer '.ApiToken::createToken($order->user_id)];
        $url = '/api/v2/review-events?order_id='.$order->id.'&limit=1';
        $consumer = new LegacyReviewConsumer;
        foreach ([false, true] as $declared) {
            $items = $declared ? [$first, $mail, $last, $resolved, $rejected, $retracted] : [$first, $last, $resolved, $rejected, $retracted];
            $urlWithVersion = $url.($declared ? '&review_stream=2' : '');
            foreach ($items as $offset => $event) {
                $through = $offset === 0 ? null : count($items);
                $response = $this->getJson($urlWithVersion.'&after='.$offset.($through === null ? '' : '&through='.$through), $headers)->assertOk();
                $page = $response->json('data');
                $this->assertTrue(ReviewPage::valid($page, $offset, $through));
                $this->assertSame($offset + 1, $page['next_after']);
                $item = $page['items'][0];
                $this->assertSame($event['event_id'], $item['event_id']);
                $this->assertSame($event['seq'], $item['seq']);
                if (! $declared) {
                    $this->assertSame([], $consumer->consume($response->getContent(), $offset, $through, $order->id));
                    $this->assertTrue($consumer->projected($item));
                    $this->assertContains($item['type'], ['accepted', 'supplement_required', 'supplement_resolved', 'rejected', 'retracted']);
                    $this->assertSame($offset + 1, $item['seq']);
                }
            }
        }
        $this->getJson($url, $headers)->assertOk();
        $this->assertFalse(ReviewMailReader::supports($order->user_id, 'https://8.8.8.8/callback'));
        $callbackId = DB::table('certum_review_notifications')->where('event_id', $mail['event_id'])->where('channel', 'callback')->value('id');
        app(ReviewDelivery::class)->run($callbackId);
        $this->assertDatabaseHas('certum_review_notifications', ['id' => $callbackId, 'status' => 'skipped_inactive']);
        Http::assertNotSent(fn ($request) => $request->url() === 'https://8.8.8.8/callback');
        $this->assertDatabaseCount('certum_review_quarantine', 0);
        $this->assertDatabaseHas('certum_review_notifications', ['event_id' => $last['event_id'], 'channel' => 'mail']);
    }

    public function test_lanes_recover_independently_and_upgrade_replays_a_legacy_checkpoint(): void
    {
        $order = $this->createReviewApplication();
        $source = ReviewSource::identity();
        DB::table('certum_review_cursors')->insert([
            'stream' => ReviewEvent::hash([$source, $order->id, 82, null]), 'source' => $source,
            'local_order_id' => $order->id, 'upstream_order_id' => 82, 'after' => 5, 'through' => 9,
        ]);
        $staleWindow = ReviewEvent::hash([$source, $order->id, 82, ['2026-01-01', '2026-01-02']]);
        DB::table('certum_review_cursors')->insert([
            'stream' => $staleWindow, 'source' => $source, 'local_order_id' => $order->id, 'upstream_order_id' => 82,
            'after' => 1, 'through' => 2, 'checked_at' => now('UTC'),
        ]);
        $waiting = $this->reviewEvent($order, 'verification_passed', 2);
        $old = $this->reviewEvent($order, 'supplement_required', 1, ['order_seq' => 3]);
        $first = $this->reviewEvent($order, 'validation_email_sent', 1, ['order_seq' => 4]);
        $this->fakeReviewPages([$waiting, $old], [$first]);
        $pull = app(ReviewPull::class);
        $this->assertSame('done', $pull->page($order->id, 82));
        $this->assertDatabaseHas('certum_review_cursors', ['stream' => $staleWindow, 'after' => 1, 'through' => 2, 'checked_at' => null]);
        $this->assertDatabaseHas('certum_review_inbox', ['event_id' => $waiting['event_id'], 'status' => 'mail_waiting']);
        $this->assertDatabaseHas('certum_review_inbox', ['event_id' => $old['event_id'], 'order_seq' => 1]);
        $this->assertSame('done', $pull->page($order->id, 82));
        $this->assertDatabaseHas('certum_review_inbox', ['event_id' => $waiting['event_id'], 'status' => 'projected']);
        $this->assertDatabaseCount('certum_review_inbox', 3);
        Http::assertSent(fn ($request) => (string) $request['after'] === '0' && ! isset($request['through']));
        Http::assertSent(fn ($request) => (string) $request['after'] === '3');
    }

    public function test_rollback_uses_legacy_checkpoint_and_upgrade_resumes_merged_checkpoint(): void
    {
        $order = $this->createReviewApplication();
        $source = ReviewSource::identity();
        $legacyKey = ['stream' => ReviewEvent::hash([$source, $order->id, 82, null])];
        $first = $this->reviewEvent($order, 'accepted', 1);
        $email = $this->reviewEvent($order, 'validation_email_sent', 1, ['order_seq' => 2]);
        $later = $this->reviewEvent($order, 'supplement_required', 2);
        $passed = $this->reviewEvent($order, 'verification_passed', 2, ['order_seq' => 4]);
        $consumer = new LegacyReviewConsumer;
        // 旧版按原 stream 读页，只写 through 和 order_seq。
        $consumeLegacy = function (array $event) use ($consumer, $legacyKey, $order, $source) {
            $cursor = DB::table('certum_review_cursors')->where($legacyKey)->first();
            $after = (int) ($cursor->after ?? 0);
            $next = $event['order_seq'];
            $items = $next > $after ? [$event] : [];
            $this->assertSame([], $consumer->consume(json_encode(['data' => ['items' => $items, 'next_after' => $next, 'through' => $next, 'has_more' => false]], JSON_THROW_ON_ERROR), $after, $cursor->through ?? null, 82));
            foreach ($items as $item) {
                app(ReviewInbox::class)->store($order, $source, 82, ReviewEvent::fromWire($item, 82), ReviewState::instanceId(), now('UTC')->toDateTimeString(), false);
            }
            app(LegacyReviewRecovery::class)->recover($order, $source, 82, ReviewState::instanceId());
            DB::table('certum_review_cursors')->updateOrInsert($legacyKey, [
                'source' => $source, 'upstream_order_id' => 82, 'local_order_id' => $order->id, 'after' => $next, 'through' => null,
            ]);
        };
        $consumeLegacy($first);
        $this->fakeReviewPages([$first, $email], [[...$later, 'order_seq' => 3], $passed]);
        $pull = app(ReviewPull::class);
        $this->assertSame('done', $pull->page($order->id, 82));
        $this->assertDatabaseHas('certum_review_cursors', $legacyKey + ['after' => 1]);
        app(ReviewInbox::class)->store($order, $source, 82, ReviewEvent::fromWire($passed, 82), ReviewState::instanceId(), now('UTC')->toDateTimeString(), false);
        $consumeLegacy($later);
        $this->assertDatabaseHas('certum_review_inbox', ['event_id' => $passed['event_id'], 'status' => 'mail_waiting', 'order_seq' => null]);
        $this->assertSame([$first['event_id'], $later['event_id']], DB::table('certum_review_inbox')->where('status', 'projected')
            ->where('order_seq', '>', 0)->orderBy('order_seq')->pluck('event_id')->all());
        $this->assertDatabaseHas('certum_review_inbox', ['event_id' => $later['event_id'], 'status' => 'projected', 'merged_seq' => null]);
        $url = '/api/v2/review-events?review_stream=2&order_id='.$order->id;
        $headers = ['Authorization' => 'Bearer '.ApiToken::createToken($order->user_id)];
        $this->getJson($url.'&after=2', $headers)->assertOk()->assertJsonPath('data.items.0.event_id', $later['event_id']);
        $this->actingAsUser($order->user)->getJson('/api/order/certum-review-timeline/'.$order->id.'?after=2')
            ->assertOk()->assertJsonPath('data.items.0.event_id', $later['event_id']);
        $this->assertSame('done', $pull->page($order->id, 82));
        Http::assertSent(fn ($request) => (string) $request['after'] === '2');
        $items = $this->getJson($url, $headers)->assertOk()->json('data.items');
        $this->assertSame(array_column([$first, $email, $later, $passed], 'event_id'), array_column($items, 'event_id'));
        $this->assertSame([1, 2, 3, 4], array_column($items, 'order_seq'));
        $this->assertDatabaseCount('certum_review_quarantine', 0);
        $this->assertDatabaseHas('certum_review_cursors', $legacyKey + ['after' => 2]);
    }

    public function test_unbound_mail_survives_legacy_binding_and_dirty_legacy_positions_block_output(): void
    {
        $order = $this->createReviewApplication();
        $source = ReviewSource::identity();
        $instance = ReviewState::instanceId();
        $inbox = app(ReviewInbox::class);
        $mail = $this->reviewEvent($order, 'verification_passed', 1, ['refer_id' => null]);
        $normal = $this->reviewEvent($order, 'accepted', 1);
        foreach ([$mail, $normal] as $event) {
            $inbox->store($order, $source, 82, ReviewEvent::fromWire($event, 82), $instance, now('UTC')->toDateTimeString(), false);
        }
        app(LegacyReviewRecovery::class)->recover($order, $source, 82, $instance);
        $this->assertDatabaseHas('certum_review_inbox', ['event_id' => $mail['event_id'], 'status' => 'mail_unbound', 'local_cert_id' => null]);
        $this->assertDatabaseHas('certum_review_inbox', ['event_id' => $normal['event_id'], 'order_seq' => 1]);
        $inbox->recover($order, $source, 82, $instance);
        $this->assertDatabaseHas('certum_review_inbox', ['event_id' => $mail['event_id'], 'status' => 'projected', 'merged_seq' => 2, 'order_seq' => null]);

        DB::table('certum_review_inbox')->where('event_id', $mail['event_id'])->update(['merged_seq' => null, 'order_seq' => 2]);
        $headers = ['Authorization' => 'Bearer '.ApiToken::createToken($order->user_id)];
        foreach (['', '&review_stream=2'] as $stream) {
            $this->getJson('/api/v2/review-events?order_id='.$order->id.$stream, $headers)->assertConflict()->assertJsonPath('data.reason_code', 'merged_sequence_conflict');
        }
        $this->actingAsUser($order->user)->getJson('/api/order/certum-review-timeline/'.$order->id)->assertConflict();
        $this->assertDatabaseCount('certum_review_quarantine', 0);
        $inbox->recover($order, $source, 82, $instance);
        $this->assertDatabaseCount('certum_review_quarantine', 1);
        $this->assertDatabaseHas('certum_review_quarantine', ['reason' => 'merged_sequence_conflict']);
    }

    public function test_legacy_projection_cannot_use_mail_as_a_stalled_predecessor(): void
    {
        $order = $this->createReviewApplication();
        $mail = $this->reviewEvent($order, 'validation_email_sent', 1);
        $blocked = $this->reviewEvent($order, 'supplement_resolved', 1, ['order_seq' => 2, 'target_event_id' => (string) Str::uuid()]);
        $later = $this->reviewEvent($order, 'rejected', 2, ['order_seq' => 3]);
        $this->fakeReviewPages([$mail, $blocked, $later]);
        $this->assertSame('done', app(ReviewPull::class)->page($order->id, 82));
        app(LegacyReviewRecovery::class)->recover($order, ReviewSource::identity(), 82, ReviewState::instanceId());
        $this->assertDatabaseHas('certum_review_inbox', ['event_id' => $mail['event_id'], 'status' => 'projected']);
        foreach ([$blocked, $later] as $event) {
            $this->assertDatabaseHas('certum_review_inbox', ['event_id' => $event['event_id'], 'status' => 'waiting', 'order_seq' => null]);
        }
    }

    public function test_conflicting_upstream_serves_legacy_then_backfills_mail_from_merged_cursor(): void
    {
        $order = $this->createReviewApplication();
        $old = $this->reviewEvent($order, 'accepted', 1);
        $mail = $this->reviewEvent($order, 'verification_passed', 1, ['order_seq' => 2]);
        $legacy = ['through' => 1, 'next_after' => 1, 'has_more' => false, 'items' => [$old]];
        $merged = ['review_stream' => 2, 'through' => 2, 'next_after' => 2, 'has_more' => false, 'items' => [$old, $mail]];
        Http::fake(['*/review-events?*' => Http::sequence()
            ->push(['code' => 0, 'data' => ['reason_code' => 'merged_sequence_conflict']], 409)
            ->push(['code' => 1, 'data' => $legacy])
            ->push(['code' => 1, 'data' => $merged])
            ->push(['code' => 0, 'data' => ['reason_code' => 'merged_sequence_conflict']], 409)
            ->push(['code' => 1, 'data' => [...$legacy, 'items' => []]])
            ->push(['code' => 1, 'data' => $merged])->push(['code' => 1, 'data' => $merged])]);
        $pull = app(ReviewPull::class);
        $this->assertSame('done', $pull->page($order->id, 82));
        $this->assertDatabaseHas('certum_review_cursors', ['review_stream' => 1, 'after' => 1]);
        $this->assertDatabaseMissing('certum_review_cursors', ['review_stream' => 2]);
        $this->assertSame('done', $pull->page($order->id, 82));
        $this->assertDatabaseMissing('certum_review_cursors', ['review_stream' => 2]);
        $this->assertSame('done', $pull->page($order->id, 82));
        $this->assertSame([[2, 0], [null, 0], [2, 1], [2, 0], [null, 1], [2, 1], [2, 0]], Http::recorded()->map(fn ($pair) => [
            isset($pair[0]['review_stream']) ? (int) $pair[0]['review_stream'] : null, (int) $pair[0]['after'],
        ])->all());
        $this->assertDatabaseHas('certum_review_inbox', ['event_id' => $mail['event_id'], 'status' => 'projected']);
        $this->assertDatabaseCount('certum_review_inbox', 2);
    }

    public function test_version_changes_again_during_switch_back_off_without_quarantine(): void
    {
        $order = $this->createReviewApplication();
        $old = $this->reviewEvent($order, 'accepted', 1);
        $page = ['through' => 1, 'next_after' => 1, 'has_more' => false, 'items' => [$old]];
        Http::fake(['*/review-events?*' => Http::sequence()
            ->push(['code' => 1, 'data' => ['review_stream' => 2, ...$page]])
            ->push(['code' => 1, 'data' => $page])
            ->push(['code' => 1, 'data' => ['review_stream' => 2, ...$page]])]);
        $pull = app(ReviewPull::class);
        $this->assertSame('done', $pull->page($order->id, 82));
        $this->assertSame('unavailable', $pull->page($order->id, 82));
        $this->assertDatabaseHas('certum_review_capabilities', ['upstream_order_id' => 82, 'status' => 'unavailable']);
        $this->assertDatabaseCount('certum_review_quarantine', 0);
        $this->assertDatabaseCount('certum_review_cursors', 1);
        $this->assertDatabaseHas('certum_review_cursors', ['review_stream' => 2, 'after' => 1]);
    }

    public function test_merged_items_cannot_advance_a_legacy_cursor(): void
    {
        $order = $this->createReviewApplication();
        $old = $this->reviewEvent($order, 'accepted', 1);
        $responses = Http::sequence();
        foreach ([['legacy_order_seq' => null], ['prior_legacy_seq' => 0], ['type' => 'verification_passed']] as $override) {
            $responses->push(['code' => 1, 'data' => ['through' => 1, 'next_after' => 1, 'has_more' => false, 'items' => [[...$old, ...$override]]]]);
        }
        Http::fake(['*/review-events?*' => $responses]);
        foreach (range(1, 3) as $count) {
            $this->assertSame('unavailable', app(ReviewPull::class)->page($order->id, 82));
            $this->assertDatabaseCount('certum_review_quarantine', $count);
            $this->travel(1)->hours();
        }
        $this->assertDatabaseCount('certum_review_cursors', 0);
        $this->assertDatabaseCount('certum_review_inbox', 0);
    }

    public function test_upstream_sequence_conflict_preserves_cursor_and_reason(): void
    {
        $order = $this->createReviewApplication();
        Http::fake(['*/review-events?*' => Http::response(['code' => 0, 'data' => ['reason_code' => 'merged_sequence_conflict']], 409)]);
        $this->assertSame('unavailable', app(ReviewPull::class)->page($order->id, 82));
        $this->assertDatabaseMissing('certum_review_cursors', ['local_order_id' => $order->id]);
        $this->assertDatabaseHas('certum_review_capabilities', ['upstream_order_id' => 82, 'status' => 'merged_sequence_conflict']);
        $this->assertDatabaseHas('certum_review_quarantine', ['reason' => 'merged_sequence_conflict']);
    }

    public static function upstreamVersions(): array
    {
        return ['旧版起步' => [[1, 1]], '中途回退' => [[2, 1]], '回退后再升级' => [[2, 1, 2]]];
    }

    #[DataProvider('upstreamVersions')]
    public function test_pull_resumes_the_cursor_of_the_returned_stream(array $versions): void
    {
        $order = $this->createReviewApplication();
        Callback::create(['user_id' => $order->user_id, 'url' => 'https://8.8.8.8/callback', 'token' => 'demo', 'status' => 1]);
        $old = [];
        foreach (range(1, 4) as $seq) {
            $old[] = $this->reviewEvent($order, 'supplement_required', $seq);
        }
        $mail = $this->reviewEvent($order, 'validation_email_sent', 1);
        $lateMail = $this->reviewEvent($order, 'verification_passed', 2);
        $version = 1;
        $length = 2;
        $resumed = false;
        Http::fake(function ($request) use (&$version, &$length, &$resumed, $old, $mail, $lateMail) {
            $events = array_slice($old, 0, $length);
            if ($version === 2) {
                array_splice($events, 1, 0, [$mail]);
                if ($resumed) {
                    $events[] = $lateMail;
                }
            }
            $after = (int) $request['after'];
            if ($after > count($events)) {
                return Http::response(['code' => 0], 422);
            }
            $items = [];
            foreach ($events as $offset => $event) {
                if ($offset >= $after) {
                    $items[] = [...$event, 'order_seq' => $offset + 1];
                }
            }

            return Http::response(['code' => 1, 'data' => [
                ...($version === 2 ? ['review_stream' => 2] : []),
                'through' => count($events), 'next_after' => count($events), 'has_more' => false, 'items' => $items,
            ]]);
        });
        $pull = app(ReviewPull::class);
        foreach ($versions as $step => $version) {
            if ($step === 1) {
                // 两种旧上游首响：顶端 2 拒绝 v2 水位 3，或顶端 3 返回空页。
                if ($versions === [2, 1]) {
                    $length = 3;
                }
                $this->assertSame('done', $pull->page($order->id, 82));
                $length = 3;
                $this->assertSame('done', $pull->page($order->id, 82));
                $length = 4;
            }
            $resumed = $step === 2;
            $this->assertSame('done', $pull->page($order->id, 82));
            $this->assertDatabaseHas('certum_review_cursors', ['review_stream' => $version,
                'after' => $length + ($version === 2 ? ($resumed ? 2 : 1) : 0)]);
            if ($version === 1 && $versions[0] === 2) {
                $this->assertDatabaseHas('certum_review_cursors', ['review_stream' => 2, 'after' => 3]);
            }
        }
        foreach ($old as $event) {
            $this->assertDatabaseHas('certum_review_inbox', ['event_id' => $event['event_id'], 'status' => 'projected']);
            foreach (['mail', 'callback'] as $channel) {
                $this->assertSame(1, DB::table('certum_review_notifications')->where('event_id', $event['event_id'])->where('channel', $channel)->count());
            }
        }
        $this->assertDatabaseCount('certum_review_quarantine', 0);
        if ($resumed) {
            $this->assertDatabaseHas('certum_review_inbox', ['event_id' => $lateMail['event_id'], 'status' => 'projected']);
        }
        $headers = ['Authorization' => 'Bearer '.ApiToken::createToken($order->user_id)];
        $items = $this->getJson('/api/v2/review-events?order_id='.$order->id, $headers)->assertOk()->json('data.items');
        $this->assertSame(array_column($old, 'event_id'), array_column($items, 'event_id'));
    }

    public function test_window_and_repair_keep_separate_frozen_pages_on_upgrade(): void
    {
        $order = $this->createReviewApplication();
        $window = [now()->subDay()->toDateTimeString(), now()->addDay()->toDateTimeString()];
        $scope = [ReviewSource::identity(), $order->id, 82, $window];
        $first = $this->reviewEvent($order, 'accepted', 1);
        $second = $this->reviewEvent($order, 'verification_passed', 1, ['order_seq' => 2]);
        $responses = Http::sequence();
        foreach ([false, true] as $repair) {
            DB::table('certum_review_cursors')->insert([
                'stream' => ReviewEvent::hash($repair ? [...$scope, 'repair'] : $scope), 'source' => $scope[0],
                'upstream_order_id' => 82, 'local_order_id' => $order->id, 'after' => 7, 'through' => 9,
            ]);
            $responses->push(['code' => 1, 'data' => ['items' => [$first], 'review_stream' => 2, 'through' => 2, 'next_after' => 1, 'has_more' => true]])
                ->push(['code' => 1, 'data' => ['items' => [$second], 'review_stream' => 2, 'through' => 2, 'next_after' => 2, 'has_more' => false]]);
        }
        Http::fake(['*/review-events?*' => $responses]);
        foreach ([false, true] as $repair) {
            $pull = app(ReviewPull::class);
            $this->assertSame('more', $pull->page($order->id, 82, $window, repair: $repair));
            $this->assertSame('done', $pull->page($order->id, 82, $window, repair: $repair));
        }
        $requests = Http::recorded()->map(fn ($pair) => [(int) $pair[0]['after'], $pair[0]['through'] ?? null])->all();
        $this->assertSame([[0, null], [1, 2], [0, null], [1, 2]], $requests);
        $this->assertSame(2, DB::table('certum_review_cursors')->where('after', 7)->where('through', 9)->count());
        $this->assertSame(1, DB::table('certum_review_cursors')->where('review_stream', 2)->where('after', 2)->whereNull('through')->count());
    }

    #[DataProvider('notices')]
    public function test_replay_records_old_mail_and_expires_pending_delivery(array $notice): void
    {
        $order = $this->createReviewApplication();
        DB::table('certum_review_sources')->where('source', ReviewSource::identity())->update(['connected_at' => now()->subWeek()]);
        $old = $this->reviewEvent($order, $notice[0], 1, ['occurred_at' => now()->subDays(3)->toISOString()]);
        $fresh = $this->reviewEvent($order, $notice[0], 2, ['observed_at' => now()->subHours(48)->toISOString()]);
        $recent = $this->reviewEvent($order, $notice[0], 3, ['occurred_at' => now()->subHours(24)->toISOString()]);
        $this->fakeReviewPages([$old, $fresh, $recent]);
        $this->assertSame('done', app(ReviewPull::class)->page($order->id, 82));
        $this->assertDatabaseHas('certum_review_inbox', ['event_id' => $old['event_id'], 'notify' => false]);
        $this->assertDatabaseMissing('certum_review_notifications', ['event_id' => $old['event_id']]);
        $delivery = $this->mailDelivery($fresh['event_id']);
        $this->assertSame('mail_pending', $delivery->status);
        $this->assertSame([], LegacyReviewRecovery::claimableDeliveryIds());
        $headers = ['Authorization' => 'Bearer '.ApiToken::createToken($order->user_id)];
        $url = '/api/v2/review-events?review_stream=2&order_id='.$order->id;
        $this->getJson($url, $headers)->assertOk()->assertJsonPath('data.items.0.notify', false)->assertJsonPath('data.items.1.notify', true);
        $mail = Mockery::mock(Email::class);
        $mail->configured = true;
        $mail->shouldReceive('isSMTP', 'isHTML', 'setSubject')->once();
        $mail->shouldReceive('addAddress', 'send')->once()->andReturnTrue();
        $this->instance(Email::class, $mail);
        $deliver = app(ReviewDelivery::class);
        $id = $this->mailDelivery($recent['event_id'])->id;
        $deliver->run($id);
        $deliver->run($id);
        $this->assertDatabaseHas('certum_review_notifications', ['id' => $id, 'status' => 'acknowledged']);
        $this->travel(1)->seconds();
        $this->getJson($url, $headers)->assertOk()->assertJsonPath('data.items.1.notify', false);
        app(ReviewDelivery::class)->run($delivery->id);
        $this->assertDatabaseHas('certum_review_notifications', ['id' => $delivery->id, 'status' => 'skipped_inactive']);
    }

    private function createReviewApplication(): Order
    {
        $this->freezeTime();
        Cache::forever('setting:group_name:ca', ['url' => 'https://upstream.example/api/v2', 'token' => 'example-test-token']);
        ReviewState::connectedAt(ReviewSource::identity(), now('UTC')->format('Y-m-d H:i:s.u'));
        Queue::fake();

        $order = $this->createTestOrder($this->createTestUser(), $this->createTestProduct([
            'ca' => 'Certum', 'source' => 'default', 'validation_type' => 'ov',
        ]));
        $this->createTestCert($order, ['api_id' => '82', 'status' => 'processing']);

        return $order;
    }

    private function reviewEvent(Order $order, string $type, int $seq, array $overrides = []): array
    {
        return CertumReviewPullTest::event($order->latestCert->refer_id, [
            'type' => $type, 'seq' => $seq, 'order_seq' => $seq,
            'event_id' => (string) Str::uuid(), 'customer_text' => null,
            ...$overrides,
        ]);
    }

    private function fakeReviewPages(array ...$pages): void
    {
        Http::preventStrayRequests();
        $responses = Http::sequence();
        foreach ($pages as $items) {
            $through = end($items)['order_seq'];
            $responses->push(['code' => 1, 'data' => [
                'review_stream' => 2, 'through' => $through, 'next_after' => $through, 'has_more' => false, 'items' => $items,
            ]]);
        }
        Http::fake(['*/review-events?*' => $responses]);
    }

    private function mailDelivery(string $eventId): ?\stdClass
    {
        return DB::table('certum_review_notifications')->where(['event_id' => $eventId, 'channel' => 'mail'])->first();
    }
}
