<?php

declare(strict_types=1);

namespace App\Services\Order\Document;

use App\Models\Callback;
use App\Models\Cert;
use App\Models\Order;
use App\Models\Scopes\UserScope;
use App\Services\Order\Action;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use stdClass;

final class ReviewDelivery
{
    public function __construct(private ReviewMail $mail) {}

    public function run(int $id): void
    {
        if (! ReviewState::enabled()) {
            return;
        }
        $state = ReviewState::activate();
        $claim = $this->claim($id, $state);
        if ($claim === null) {
            return;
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

            return;
        }

        try {
            $status = app(Action::class)->certumReviewCallback($destination, [
                'id' => (int) $row->local_order_id,
                'kind' => 'certum_review_v1',
                'origin_id' => $row->origin_id,
                'event_id' => $row->event_id,
                'application_ref' => $row->application_ref,
                'delivery_key' => $delivery->delivery_key,
            ], $lookup);
        } catch (ConnectionException) {
            $status = 'unknown';
        }

        $this->recordResult($id, $status);
    }

    private function recordResult(int $id, string $status): void
    {
        DB::table('certum_review_notifications')->where('id', $id)->whereIn('status', ['sending', 'unknown'])
            ->update(['status' => $status, 'checked_at' => now('UTC')->format('Y-m-d H:i:s.u')]);
    }

    private function claim(int $id, stdClass $state): ?array
    {
        $deliveryQuery = DB::table('certum_review_notifications')->where('id', $id);
        $candidate = (clone $deliveryQuery)->first();
        if ($candidate === null || ! in_array($candidate->status, ['pending', 'sending', 'unknown'], true)) {
            return null;
        }
        $orderId = DB::table('certum_review_inbox')->where('id', $candidate->inbox_id)->value('local_order_id');

        return DB::transaction(function () use ($deliveryQuery, $orderId, $state) {
            $order = Order::withoutGlobalScope(UserScope::class)->lockForUpdate()->find($orderId);
            $delivery = (clone $deliveryQuery)->lockForUpdate()->first();
            $row = DB::table('certum_review_inbox')->where('id', $delivery->inbox_id)->first();
            $event = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
            $lookup = in_array($delivery->status, ['sending', 'unknown'], true);
            if ($delivery->status !== 'pending' && (! $lookup || $delivery->checked_at > now('UTC')->subMinutes(2)->format('Y-m-d H:i:s.u'))) {
                return null;
            }

            if ($delivery->channel === 'mail') {
                if ($lookup) {
                    $deliveryQuery->update(['status' => 'unknown', 'checked_at' => now('UTC')->format('Y-m-d H:i:s.u')]);

                    return null;
                }

                if (! $order || (int) $order->user_id !== (int) $delivery->user_id || ! $this->shouldSend($order, $row, $event, $state)) {
                    $deliveryQuery->update(['status' => 'skipped_inactive', 'checked_at' => now('UTC')->format('Y-m-d H:i:s.u')]);

                    return null;
                }
                [$status, $notification, $user] = $this->mail->prepare($order, $delivery, $event);
                $deliveryQuery->update([
                    'status' => $status, 'notification_id' => $notification?->id,
                    'checked_at' => now('UTC')->format('Y-m-d H:i:s.u'),
                ]);

                return $status === 'sending' ? [$delivery, $row, null, false, $notification, $user] : null;
            }

            $destination = Callback::withoutGlobalScope(UserScope::class)
                ->where('user_id', $delivery->user_id)->where('status', 1)->find($delivery->destination_id);
            $status = match (true) {
                ! $order || (int) $order->user_id !== (int) $delivery->user_id => $lookup ? 'unknown' : 'skipped_owner_changed',
                ! $destination || hash('sha256', $destination->url) !== $delivery->destination_sha256 => $lookup ? 'unknown' : 'skipped_destination_changed',
                ! $lookup && ! $this->shouldSend($order, $row, $event, $state) => 'skipped_inactive',
                default => $lookup ? 'unknown' : 'sending',
            };
            $deliveryQuery->update(['status' => $status, 'checked_at' => now('UTC')->format('Y-m-d H:i:s.u')]);
            if (! in_array($status, ['sending', 'unknown'], true) || ! $order || ! $destination
                || (int) $order->user_id !== (int) $delivery->user_id
                || hash('sha256', $destination->url) !== $delivery->destination_sha256) {
                return null;
            }

            return [$delivery, $row, $destination, $lookup, null, null];
        }, 3);
    }

    private function shouldSend(Order $order, stdClass $row, array $event, stdClass $state): bool
    {
        if ($row->status !== 'projected' || ! $row->notify || $event['historical']
            || ReviewEvent::time($event['occurred_at'] ?? $event['observed_at']) < $state->enabled_at
            || ReviewEvent::time($event['recorded_at']) < $state->enabled_at) {
            return false;
        }
        if ($event['type'] === 'retracted') {
            return true;
        }
        $cert = Cert::find($row->local_cert_id);
        if (! $cert || $cert->order_id !== $order->id) {
            return false;
        }
        if ($event['type'] === 'supplement_required' && ($order->latest_cert_id !== $cert->id
            || ! in_array($cert->getRawOriginal('status'), ['processing', 'approving'], true))) {
            return false;
        }
        if ($event['type'] === 'rejected' && ! in_array($order->latest_cert_id, [$cert->id, $cert->last_cert_id], true)) {
            return false;
        }

        return ! DB::table('certum_review_inbox')->where('local_cert_id', $cert->id)->where('status', 'projected')
            ->where('seq', '>', $row->seq)->where(function ($query) use ($row, $event) {
                $query->where('payload->target_event_id', $row->event_id);
                if ($event['type'] === 'supplement_required') {
                    $query->orWhereIn('payload->type', ['accepted', 'rejected']);
                }
            })->exists();
    }
}
