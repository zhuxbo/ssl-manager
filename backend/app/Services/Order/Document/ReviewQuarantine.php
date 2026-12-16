<?php

declare(strict_types=1);

namespace App\Services\Order\Document;

use Illuminate\Support\Facades\DB;

final class ReviewQuarantine
{
    public static function record(string $source, int $orderId, int $upstream, ?int $after, ?int $through, ?int $index, mixed $item, string $reason, int $version = 1): void
    {
        // Hash the received item without retaining its potentially unsafe text.
        $digest = hash('sha256', json_encode($item, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        $position = is_array($item) ? ReviewPage::position($item['order_seq'] ?? null) : null;
        $identity = ReviewEvent::hash([$source, $orderId, $upstream, $after, $through, $index, $digest, $reason, ...($version === 1 ? [] : [$version])]);
        DB::table('certum_review_quarantine')->insertOrIgnore([
            'fingerprint' => $identity,
            'source' => $source,
            'local_order_id' => $orderId,
            'upstream_order_id' => $upstream,
            'page_after' => $after,
            'through' => $through,
            'item_index' => $index,
            'upstream_order_seq' => $position, 'review_stream' => $version,
            'item_sha256' => $digest,
            'reason' => $reason,
            'recorded_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);
    }

    public static function hasLegacyMailPosition(int $orderId, bool $record = false): bool
    {
        $rows = DB::table('certum_review_inbox')->useWritePdo()->where('local_order_id', $orderId)
            ->where('mail_lane', true)->whereNotNull('order_seq');
        if (! $record) {
            return $rows->exists();
        }

        $found = false;
        foreach ($rows->cursor() as $dirty) {
            self::record($dirty->source, $orderId, (int) $dirty->upstream_order_id, null, null, null,
                json_decode($dirty->payload, true, flags: JSON_THROW_ON_ERROR), 'merged_sequence_conflict', 2);

            $found = true;
        }

        return $found;
    }

    public static function confirmProjection(string $source, int $orderId, int $upstream, array $event, int $version, ?int $legacyPosition): void
    {
        $scope = ['source' => $source, 'local_order_id' => $orderId, 'upstream_order_id' => $upstream];
        if (DB::table('certum_review_inbox')->where($scope)->where([
            'origin_id' => $event['origin_id'], 'event_id' => $event['event_id'], 'status' => 'projected',
        ])->exists()) {
            $unresolved = DB::table('certum_review_quarantine')->where($scope)->where('reason', 'invalid_item')->whereNull('resolved_at');
            $positions = $version === 2 ? [2 => $event['order_seq']] : [];
            if ($legacyPosition !== null && $legacyPosition <= $event['order_seq']) {
                $positions[1] = $legacyPosition;
            }
            foreach ($positions as $stream => $position) {
                (clone $unresolved)->where('review_stream', $stream)->where('upstream_order_seq', $position)
                    ->update(['resolved_at' => now('UTC')->format('Y-m-d H:i:s.u')]);
            }
        }
    }
}
