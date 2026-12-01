<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Models\NotificationTemplate;
use App\Services\Notification\Builders\CertumReviewNotificationBuilder;
use App\Services\Order\Document\ReviewEvent;
use App\Services\Order\Document\ReviewMail;
use App\Services\Order\Document\ReviewSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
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
        $event = CertumReviewPullTest::event('test-ref', ['type' => $type, 'seq' => 2]);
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
            'payload' => json_encode(['type' => $laterType], JSON_THROW_ON_ERROR), 'received_at' => now('UTC'),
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
    public function test_user_can_disable_each_notice_independently(array $notice): void
    {
        [$type, $code] = $notice;
        $user = $this->createTestUser();
        $order = $this->createTestOrder($user, $this->createTestProduct());
        $otherCode = $code === 'certum_validation_email_sent' ? 'certum_verification_passed' : 'certum_validation_email_sent';
        $this->actingAsUser($user)->getJson('/api/setting/notification-preferences')
            ->assertOk()->assertJsonPath("data.$code", true)->assertJsonPath("data.$otherCode", true);
        $this->putJson('/api/setting/notification-preferences', [$code => false])
            ->assertOk()->assertJsonPath("data.$code", false)->assertJsonPath("data.$otherCode", true);

        $result = app(ReviewMail::class)->prepare($order, (object) [
            'user_id' => $user->id,
            'destination_sha256' => hash('sha256', $user->email),
        ], ['type' => $type]);
        $this->assertSame(['skipped_preference', null, null], $result);
    }
}
