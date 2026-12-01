<?php

declare(strict_types=1);

namespace App\Services\Order\Document;

use App\Models\Callback;
use App\Models\Order;
use App\Models\Scopes\UserScope;
use App\Services\Order\Action;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class ReviewDelivery
{
    public const int MAX_LOOKUPS = 6;

    public function __construct(private ReviewMail $mail) {}

    public function run(int $id): ?int
    {
        $claim = $this->claim($id);
        if ($claim === null || is_int($claim)) {
            return $claim;
        }
        [$delivery, $row, $destination, $lookup, $notification, $user] = $claim;
        if ($delivery->channel === 'mail') {
            $status = $this->mail->send($notification, $user, $delivery->delivery_key);
            DB::transaction(function () use ($id, $notification, $status) {
                if ($status === 'acknowledged') {
                    $notification->markAsSent();
                } elseif ($status !== 'unknown') {
                    $notification->markAsFailed();
                }
                $this->recordResult($id, $status);
            });

            return null;
        }

        $reason = null;
        try {
            $status = app(Action::class)->certumReviewCallback($destination, [
                'id' => (int) $row->local_order_id,
                'kind' => 'certum_review_v1',
                'origin_id' => $row->origin_id,
                'event_id' => $row->event_id,
                'application_ref' => $row->application_ref,
                'delivery_key' => $delivery->delivery_key,
            ], $lookup, $reason);
        } catch (ConnectionException) {
            $status = 'unknown';
            $reason = 'connection_failed';
        }

        $this->recordResult($id, $status, $reason);
        if ($status === 'unknown' && $delivery->lookup_attempts >= self::MAX_LOOKUPS) {
            Log::warning('Certum 审核回调仍未确认', ['delivery_id' => $id]);
        }

        return null;
    }

    private function recordResult(int $id, string $status, ?string $reason = null): void
    {
        DB::table('certum_review_notifications')->where('id', $id)->whereIn('status', ['sending', 'unknown'])
            ->update([
                'status' => $status, 'checked_at' => now('UTC')->format('Y-m-d H:i:s.u'),
                'failure_reason' => $reason,
            ]);
    }

    private function claim(int $id): array|int|null
    {
        $deliveryQuery = DB::table('certum_review_notifications')->where('id', $id);
        $candidate = (clone $deliveryQuery)->first();
        if ($candidate === null) {
            return null;
        }
        $orderId = DB::table('certum_review_inbox')->where('id', $candidate->inbox_id)->value('local_order_id');

        return DB::transaction(function () use ($deliveryQuery, $orderId) {
            $order = Order::withoutGlobalScope(UserScope::class)->lockForUpdate()->find($orderId);
            $delivery = (clone $deliveryQuery)->lockForUpdate()->first();
            $row = DB::table('certum_review_inbox')->where('id', $delivery->inbox_id)->first();
            $event = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
            $lookup = in_array($delivery->status, ['sending', 'unknown'], true);
            $resumableMail = $delivery->channel === 'mail' && $delivery->notification_id === null
                && in_array($delivery->status, ['waiting_template', 'mail_wait_template', 'skipped_template_missing'], true);
            $now = now('UTC');
            $checkedAt = $now->format('Y-m-d H:i:s.u');
            if ($delivery->next_check_at !== null && $delivery->next_check_at > $checkedAt) {
                return null;
            }
            if ($lookup) {
                if ($delivery->checked_at > $now->copy()->subMinutes(2)->format('Y-m-d H:i:s.u')
                    || $delivery->lookup_attempts >= self::MAX_LOOKUPS) {
                    return null;
                }
            } elseif (! in_array($delivery->status, ['pending', 'mail_pending'], true) && ! $resumableMail) {
                return null;
            }

            if ($delivery->channel === 'mail') {
                if ($delivery->status === 'unknown') {
                    return null;
                }
                if ($lookup) {
                    $deliveryQuery->update(['status' => 'unknown', 'checked_at' => now('UTC')->format('Y-m-d H:i:s.u')]);

                    return null;
                }

                if (! $order || (int) $order->user_id !== (int) $delivery->user_id || ! ReviewEvent::shouldNotify($order, $row, $event)) {
                    $deliveryQuery->update(['status' => 'skipped_inactive', 'checked_at' => now('UTC')->format('Y-m-d H:i:s.u')]);

                    return null;
                }
                [$status, $notification, $user] = $this->mail->prepare($order, $delivery, $event);
                $waiting = $status === 'waiting_template';
                if ($waiting && $row->mail_lane) {
                    $status = 'mail_wait_template';
                }
                $deliveryQuery->update([
                    'status' => $status, 'notification_id' => $notification?->id,
                    'checked_at' => $checkedAt,
                    'next_check_at' => $waiting ? $now->copy()->addMinutes(15)->format('Y-m-d H:i:s.u') : null,
                    'failure_reason' => $waiting ? 'template_missing' : null,
                ]);
                if ($waiting && $delivery->status !== $status) {
                    Log::warning('Certum 审核邮件缺少专用模板', ['delivery_id' => $delivery->id, 'type' => $event['type']]);
                }

                return $status === 'sending' ? [$delivery, $row, null, false, $notification, $user] : null;
            }

            $destination = Callback::withoutGlobalScope(UserScope::class)
                ->where('user_id', $delivery->user_id)->where('status', 1)->find($delivery->destination_id);
            $status = match (true) {
                ! $order || (int) $order->user_id !== (int) $delivery->user_id => $lookup ? 'unknown' : 'skipped_owner_changed',
                ! $destination || hash('sha256', $destination->url) !== $delivery->destination_sha256 => $lookup ? 'unknown' : 'skipped_destination_changed',
                ! $lookup && ReviewEvent::isMailNotice($event['type']) && ! ReviewMailReader::supports($order->user_id, $destination->url) => 'skipped_inactive',
                ! $lookup && ! ReviewEvent::shouldNotify($order, $row, $event) => 'skipped_inactive',
                default => $lookup ? 'unknown' : 'sending',
            };
            if (($status === 'sending') && ($delay = $this->reserveCallback($delivery, $order->id, $checkedAt)) !== null) {
                $deliveryQuery->update(['next_check_at' => $now->copy()->addSeconds($delay)->format('Y-m-d H:i:s.u')]);

                return $delay;
            }
            if ($lookup) {
                $delivery->lookup_attempts++;
            }
            $deliveryQuery->update([
                'status' => $status, 'checked_at' => $checkedAt,
                'lookup_attempts' => $delivery->lookup_attempts,
                'next_check_at' => $lookup ? $now->copy()->addSeconds(min(3600, 120 * 2 ** $delivery->lookup_attempts))->format('Y-m-d H:i:s.u') : null,
            ]);
            if (! in_array($status, ['sending', 'unknown'], true) || ! $order || ! $destination
                || (int) $order->user_id !== (int) $delivery->user_id
                || hash('sha256', $destination->url) !== $delivery->destination_sha256) {
                return null;
            }

            return [$delivery, $row, $destination, $lookup, null, null];
        }, 3);
    }

    private function reserveCallback(\stdClass $delivery, int $orderId, string $now): ?int
    {
        $slot = ReviewEvent::hash([$delivery->user_id, $delivery->destination_sha256, $orderId]);
        $query = DB::table('certum_review_callback_slots')->where('slot', $slot);
        $next = ReviewState::lockedValue('certum_review_callback_slots', ['slot' => $slot], 'next_at', ['next_at' => $now]);
        $time = Carbon::parse($now, 'UTC');
        if ($next > $now) {
            return max(1, (int) ceil($time->diffInSeconds(Carbon::parse($next, 'UTC'))));
        }
        $query->update(['next_at' => $time->addSeconds(10)->format('Y-m-d H:i:s.u')]);

        return null;
    }
}
