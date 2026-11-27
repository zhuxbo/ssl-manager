<?php

declare(strict_types=1);

namespace App\Services\Order\Document;

use App\Models\Notification;
use App\Models\NotificationTemplate;
use App\Models\Order;
use App\Models\User;
use App\Services\Notification\Builders\CertumReviewNotificationBuilder;
use App\Services\Notification\NotificationRepository;
use App\Utils\Email;
use stdClass;
use Throwable;

final class ReviewMail
{
    public function __construct(
        private CertumReviewNotificationBuilder $builder,
        private NotificationRepository $notifications,
    ) {}

    /** @return array{string, ?Notification, ?User} */
    public function prepare(Order $order, stdClass $delivery, array $event): array
    {
        $user = User::find($delivery->user_id);
        if (! $user || ! filter_var($user->email, FILTER_VALIDATE_EMAIL)) {
            return ['skipped_no_email', null, null];
        }
        if (hash('sha256', $user->email) !== $delivery->destination_sha256) {
            return ['skipped_destination_changed', null, null];
        }
        $code = CertumReviewNotificationBuilder::template($event['type']);
        $stored = json_decode($user->getRawOriginal('notification_settings') ?? '[]', true);
        $preferences = $stored['mail'] ?? $stored;
        if (! $user->allowsNotification($code) || ! ($preferences[$code] ?? true)) {
            return ['skipped_preference', null, null];
        }

        $template = NotificationTemplate::where('code', $code)->first();
        if ($template === null || $template->status !== 1) {
            return [$template === null ? 'waiting_template' : 'skipped_template_disabled', null, null];
        }
        $notification = $this->notifications->createNotification(
            $user,
            $template,
            $this->notifications->preparePayload($template, $this->builder->build($order, $event, $delivery->delivery_key)),
            Notification::STATUS_SENDING,
        );

        return ['sending', $notification, $user];
    }

    public function send(Notification $notification, User $user, string $key): string
    {
        try {
            $mail = app(Email::class);
            if (! $mail->configured) {
                return 'skipped_unconfigured';
            }
            $mail->isSMTP();
            $mail->isHTML();
            $mail->Timeout = 10;
            $mail->MessageID = '<'.$key.'@certum-review.invalid>';
            if (! $mail->addAddress($user->email)) {
                return 'failed';
            }
            $template = $notification->template;
            if (! $template instanceof NotificationTemplate) {
                return 'failed';
            }
            $mail->setSubject($template->name);
            $mail->Body = $template->render(CertumReviewNotificationBuilder::renderData($notification->data ?? []));

            return $mail->send() ? 'acknowledged' : 'unknown';
        } catch (Throwable) {
            return 'unknown';
        }
    }
}
