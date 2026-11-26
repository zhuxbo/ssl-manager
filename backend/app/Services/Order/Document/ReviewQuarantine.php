<?php

declare(strict_types=1);

namespace App\Services\Order\Document;

use Illuminate\Support\Facades\DB;

final class ReviewQuarantine
{
    public static function record(string $source, int $orderId, int $upstream, ?int $after, ?int $through, ?int $index, mixed $item, string $reason): void
    {
        // Hash the received item without retaining its potentially unsafe text.
        $digest = hash('sha256', json_encode($item, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        $position = is_array($item) ? ReviewPage::position($item['order_seq'] ?? null) : null;
        $identity = ReviewEvent::hash([$source, $orderId, $upstream, $after, $through, $index, $digest, $reason]);
        DB::table('certum_review_quarantine')->insertOrIgnore([
            'fingerprint' => $identity,
            'source' => $source,
            'local_order_id' => $orderId,
            'upstream_order_id' => $upstream,
            'page_after' => $after,
            'through' => $through,
            'item_index' => $index,
            'upstream_order_seq' => $position,
            'item_sha256' => $digest,
            'reason' => $reason,
            'recorded_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);
    }

    public static function confirmProjection(string $source, int $orderId, int $upstream, array $event): void
    {
        $scope = ['source' => $source, 'local_order_id' => $orderId, 'upstream_order_id' => $upstream];
        if (DB::table('certum_review_inbox')->where($scope)->where([
            'origin_id' => $event['origin_id'], 'event_id' => $event['event_id'], 'status' => 'projected',
        ])->exists()) {
            DB::table('certum_review_quarantine')->where($scope)->where('reason', 'invalid_item')
                ->where('upstream_order_seq', $event['order_seq'])->whereNull('resolved_at')
                ->update(['resolved_at' => now('UTC')->format('Y-m-d H:i:s.u')]);
        }
    }
}
