<?php

declare(strict_types=1);

namespace App\Services\Order\Document;

final class ReviewPage
{
    public const int MAX_INTEGER = 9007199254740991;

    public static function position(mixed $value): ?int
    {
        return is_int($value) && $value > 0 && $value <= self::MAX_INTEGER ? $value : null;
    }

    public static function valid(array $data, int $after, ?int $through): bool
    {
        $high = $data['through'] ?? null;
        $next = $data['next_after'] ?? null;
        $more = $data['has_more'] ?? null;
        $items = $data['items'] ?? null;
        if (! is_int($high) || ! is_int($next) || ! is_bool($more) || ! is_array($items) || ! array_is_list($items)
            || count($items) > 50 || $high < $after || $high > self::MAX_INTEGER || ($through !== null && $high !== $through)
            || $next < $after || ($more ? $next >= $high || $next === $after : $next !== $high)) {
            return false;
        }

        $position = $after;
        foreach ($items as $item) {
            if (($data['review_stream'] ?? 1) !== 2 && is_array($item)
                && (array_key_exists('legacy_order_seq', $item) || array_key_exists('prior_legacy_seq', $item)
                    || (is_string($item['type'] ?? null) && ReviewEvent::isMailNotice($item['type'])))) {
                return false;
            }
            $candidate = self::position(is_array($item) ? ($item['order_seq'] ?? null) : null);
            if ($candidate === null) {
                continue;
            }
            if ($candidate <= $position || $candidate > $next) {
                return false;
            }
            $position = $candidate;
        }

        // A continuing window must attest its last item, even when the body is malformed.
        $last = $items === [] ? null : $items[array_key_last($items)];

        return ! $more || (is_array($last) && self::position($last['order_seq'] ?? null) === $next);
    }
}
