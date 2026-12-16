<?php

declare(strict_types=1);

namespace App\Services\Order\Document;

use App\Jobs\DeliverCertumReviewEvent;
use App\Models\Callback;
use App\Models\Order;
use App\Models\Scopes\UserScope;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use stdClass;

final class ReviewOutbox
{
    public function record(Order $order, stdClass $row, array $event, string $instance): void
    {
        if (! $row->notify || $event['historical'] || ! ReviewEvent::isNotifiableType($event['type'])) {
            return;
        }
        if (ReviewEvent::isMailNotice($event['type']) && ! ReviewEvent::shouldNotify($order, $row, $event)) {
            return;
        }
        $correction = $event['type'] === 'retracted';
        $callback = Callback::withoutGlobalScope(UserScope::class)->where('user_id', $order->user_id)->where('status', 1)->first();
        $user = User::find($order->user_id);

        foreach (['callback', 'mail'] as $channel) {
            $previous = $correction ? $this->original($order, $event, $channel) : null;
            if ($correction && $previous === null) {
                continue;
            }
            $destination = $channel === 'callback' ? $callback?->id : $user?->id;
            $address = $channel === 'callback' ? $callback?->url : $user?->email;
            $key = $destination === null ? null : ReviewEvent::hash([$instance, $destination, $row->origin_id, $row->event_id, $channel]);
            $this->insert($order, $row, $channel, $destination, $address, $key, $previous);
        }
    }

    private function original(Order $order, array $event, string $channel): ?stdClass
    {
        return DB::table('certum_review_notifications')->where([
            'origin_id' => $event['origin_id'],
            'event_id' => $event['target_event_id'],
            'user_id' => $order->user_id,
            'channel' => $channel,
        ])->whereIn('status', ['sending', 'unknown', 'acknowledged', 'legacy_ack'])->first();
    }

    private function insert(Order $order, stdClass $row, string $channel, ?int $destination, ?string $address, ?string $key, ?stdClass $previous): void
    {
        $fingerprint = $address ? hash('sha256', $address) : null;
        $status = match (true) {
            $previous !== null && $previous->destination_sha256 !== $fingerprint => 'skipped_destination_changed',
            ! $address => $channel === 'mail' ? 'skipped_no_email' : 'skipped_unconfigured',
            default => $row->mail_lane ? 'mail_pending' : 'pending',
        };
        $identity = ['origin_id' => $row->origin_id, 'event_id' => $row->event_id, 'user_id' => $order->user_id, 'channel' => $channel];
        $inserted = DB::table('certum_review_notifications')->insertOrIgnore([
            ...$identity,
            'inbox_id' => $row->id,
            'destination_id' => $destination,
            'destination_sha256' => $fingerprint,
            'delivery_key' => $key,
            'status' => $status,
            'created_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);
        if ($inserted === 1 && in_array($status, ['pending', 'mail_pending'], true)) {
            $id = DB::table('certum_review_notifications')->where($identity)->value('id');
            DeliverCertumReviewEvent::dispatch((int) $id)->onQueue(config('queue.names.notifications'))->afterCommit();
        }
    }
}
