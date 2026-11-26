<?php

declare(strict_types=1);

namespace App\Services\Order\Document;

use App\Models\Order;
use App\Services\Order\Api\default\Api;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ReviewPull
{
    public function __construct(private Api $api, private ReviewInbox $inbox) {}

    /**
     * A page is the checkpoint. Network requests take place before the order lock.
     *
     * @return 'done'|'more'|'unsupported'|'unavailable'
     */
    public function page(int $orderId, int $upstream, ?array $window = null, ?string $confirmedSource = null): string
    {
        if (($source = ReviewSource::identity()) === null
            || ! ReviewSource::orders($upstream)->whereKey($orderId)->exists()) {
            return 'unavailable';
        }
        $stream = ReviewEvent::hash([$source, $orderId, $upstream, $window]);
        $query = DB::table('certum_review_cursors')->where('stream', $stream);
        $cursor = (clone $query)->first();
        $after = (int) ($cursor->after ?? 0);
        $through = isset($cursor->through) ? (int) $cursor->through : null;

        try {
            if ($confirmedSource !== $source) {
                $probeKey = 'certum_review_unsupported_'.$source;
                if (Cache::get($probeKey)) {
                    return 'unsupported';
                }
                $capabilities = $this->api->reviewRead('get', ['order_id' => $upstream]);
                if ($capabilities === null) {
                    return 'unavailable';
                }
                if (($capabilities['review_events_v1']['version'] ?? null) !== 1
                    || ($capabilities['review_events_v1']['path'] ?? null) !== ReviewState::CAPABILITY['path']) {
                    Cache::put($probeKey, true, 60);

                    return 'unsupported';
                }
            }
            $data = $this->api->reviewRead('review-events', array_filter([
                'order_id' => $upstream, 'after' => $after, 'through' => $through, 'limit' => 50,
            ], static fn ($value) => $value !== null));

            $events = $data === null ? null : $this->validatePage($data, $after, $through, $upstream);
        } catch (ConnectionException|ValidationException) {
            return 'unavailable';
        }

        if ($events === null || ReviewSource::identity() !== $source) {
            return 'unavailable';
        }

        $instance = ReviewState::instanceId();
        $observedAt = now('UTC')->format('Y-m-d H:i:s.u');

        return DB::transaction(function () use ($orderId, $source, $instance, $observedAt, $upstream, $stream, $query, $after, $through, $data, $events, $window) {
            $order = ReviewSource::orders($upstream)->whereKey($orderId)->lockForUpdate()->first();
            if (! $order instanceof Order) {
                return 'unavailable';
            }
            $current = (clone $query)->lockForUpdate()->first();
            if ((int) ($current->after ?? 0) !== $after || (isset($current->through) ? (int) $current->through : null) !== $through) {
                return 'more';
            }
            $connectedAt = ReviewState::connectedAt($source, $observedAt);
            foreach ($events as $event) {
                $eventTime = ReviewEvent::time($event['occurred_at'] ?? $event['observed_at']);
                if ($window === null || ($eventTime >= $window[0] && $eventTime < $window[1])) {
                    $this->inbox->store($order, $source, $upstream, $event, $instance, $connectedAt, $window !== null);
                }
            }
            $this->inbox->recover($order, $source, $upstream, $instance);
            DB::table('certum_review_hints')->where('source', $source)->where('upstream_order_id', $upstream)
                ->whereNull('consumed_at')->whereExists(fn ($query) => $query->selectRaw('1')->from('certum_review_inbox as inbox')
                ->where('inbox.source', $source)->where('inbox.local_order_id', $orderId)->where('inbox.status', 'projected')
                ->whereColumn('inbox.origin_id', 'certum_review_hints.origin_id')
                ->whereColumn('inbox.event_id', 'certum_review_hints.event_id')
                ->whereColumn('inbox.application_ref', 'certum_review_hints.application_ref'))
                ->update(['consumed_at' => now('UTC')->format('Y-m-d H:i:s.u'), 'local_order_id' => $orderId]);
            DB::table('certum_review_cursors')->updateOrInsert(['stream' => $stream], [
                'source' => $source,
                'upstream_order_id' => $upstream,
                'local_order_id' => $orderId,
                'after' => $data['next_after'],
                'through' => $data['has_more'] ? $data['through'] : null,
                'checked_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);

            return $data['has_more'] ? 'more' : 'done';
        }, 3);
    }

    private function validatePage(array $data, int $after, ?int $through, int $upstream): ?array
    {
        $high = $data['through'] ?? null;
        $next = $data['next_after'] ?? null;
        $more = $data['has_more'] ?? null;
        $items = $data['items'] ?? null;
        if (! is_int($high) || ! is_int($next) || ! is_bool($more) || ! is_array($items) || ! array_is_list($items)
            || count($items) > 50 || $high < $after || ($through !== null && $high !== $through)
            || $next < $after || ($more ? $next >= $high || $next === $after : $next !== $high)) {
            return null;
        }
        $position = $after;
        $events = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                return null;
            }
            $event = ReviewEvent::fromWire($item, $upstream);
            if ($event['order_seq'] <= $position || $event['order_seq'] > $next) {
                return null;
            }
            $position = (int) $event['order_seq'];
            $events[] = $event;
        }

        return $more && $position !== $next ? null : $events;
    }
}
