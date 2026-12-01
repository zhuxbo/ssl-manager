<?php

declare(strict_types=1);

namespace App\Services\Order\Document;

use App\Models\Order;
use App\Services\Order\Api\default\Api;
use App\Support\ApiErrorCode;
use App\Support\RuntimeCache;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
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
    public function page(int $orderId, int $upstream, ?array $window = null, ?string $confirmedSource = null, ?int $confirmedRevision = null, bool $repair = false): string
    {
        if (($source = ReviewSource::identity()) === null
            || ! ReviewSource::orders($upstream)->whereKey($orderId)->exists()) {
            return 'unavailable';
        }
        $repair = $repair && $window !== null;
        $scope = [$source, $orderId, $upstream, $window];
        $stream = ReviewEvent::hash($repair ? [...$scope, 'repair'] : $scope);
        $query = DB::table('certum_review_cursors')->where('stream', $stream);
        $cursor = (clone $query)->first();
        $cursor = ($cursor->review_stream ?? 1) === 2 ? $cursor : null;
        $after = (int) ($cursor->after ?? 0);
        $through = isset($cursor->through) ? (int) $cursor->through : null;

        $revision = ReviewState::sourceRevision();
        if (($confirmedSource !== null && $confirmedSource !== $source)
            || ($confirmedRevision !== null && $confirmedRevision !== $revision)) {
            return 'unavailable';
        }
        $capability = ReviewCapability::status($source, $upstream);
        if (ReviewCapability::deferred($capability)) {
            return $capability->status === 'unsupported' ? 'unsupported' : 'unavailable';
        }

        $lock = RuntimeCache::lock('certum-review-pull:'.$source.':'.$upstream, 35);
        if (! $lock->get()) {
            return 'unavailable';
        }

        try {
            return $this->fetch($orderId, $upstream, $source, $window, $stream, $after, $through, $revision, $repair);
        } finally {
            $lock->release();
        }
    }

    private function fetch(int $orderId, int $upstream, string $source, ?array $window, string $stream, int $after, ?int $through, int $revision, bool $repair): string
    {
        $query = DB::table('certum_review_cursors')->where('stream', $stream);
        try {
            $response = $this->api->reviewRead(array_filter([
                'order_id' => $upstream, 'after' => $after, 'through' => $through, 'limit' => 50, 'review_stream' => 2,
            ], static fn ($value) => $value !== null), $source);
        } catch (ConnectionException) {
            $response = null;
        }

        $data = $response?->status() === 200 && $response->json('code') === 1 ? $response->json('data') : null;
        if (! is_array($data) || ! is_array($response->object()->data->items ?? null) || ! ReviewPage::valid($data, $after, $through)) {
            return $this->failed($source, $orderId, $upstream, $revision, $after, $through, $response, $data);
        }

        $instance = ReviewState::instanceId();
        $observedAt = now('UTC')->format('Y-m-d H:i:s.u');

        return DB::transaction(function () use ($orderId, $source, $instance, $observedAt, $upstream, $stream, $query, $after, $through, $data, $window, $revision, $repair) {
            if (! ReviewState::sourceCurrent($source, $revision)) {
                return 'unavailable';
            }
            $order = ReviewSource::orders($upstream)->whereKey($orderId)->lockForUpdate()->first();
            if (! $order instanceof Order) {
                return 'unavailable';
            }
            $current = (clone $query)->lockForUpdate()->first();
            $current = ($current->review_stream ?? 1) === 2 ? $current : null;
            if ((int) ($current->after ?? 0) !== $after || (isset($current->through) ? (int) $current->through : null) !== $through) {
                return 'more';
            }
            $connectedAt = ReviewState::connectedAt($source, $observedAt);
            $version = ($data['review_stream'] ?? 1) === 2 ? 2 : 1;
            $rechecked = [];
            foreach ($data['items'] as $index => $item) {
                try {
                    if (! is_array($item) || ReviewPage::position($item['order_seq'] ?? null) === null) {
                        ReviewQuarantine::record($source, $orderId, $upstream, $after, $data['through'], $index, $item, 'invalid_item', $version);

                        continue;
                    }
                    $event = ReviewEvent::fromWire($item, $upstream);
                } catch (ValidationException) {
                    ReviewQuarantine::record($source, $orderId, $upstream, $after, $data['through'], $index, $item, 'invalid_item', $version);

                    continue;
                }
                $eventTime = ReviewEvent::time($event['occurred_at'] ?? $event['observed_at']);
                if ($window === null || ($eventTime >= $window[0] && $eventTime < $window[1])) {
                    $this->inbox->store($order, $source, $upstream, $event, $instance, $connectedAt, $window !== null);
                    if ($repair) {
                        $legacyPosition = $version === 1 ? $event['order_seq'] : ReviewPage::position($item['legacy_order_seq'] ?? null);
                        $rechecked[] = [$event, ReviewEvent::isMailNotice($event['type']) ? null : $legacyPosition];
                    }
                }
            }
            ReviewCapability::confirm($source, $upstream);
            $this->inbox->recover($order, $source, $upstream, $instance, $window);
            foreach ($rechecked as [$event, $legacyPosition]) {
                ReviewQuarantine::confirmProjection($source, $orderId, $upstream, $event, $version, $legacyPosition);
            }
            DB::table('certum_review_hints')->where('source', $source)->where('upstream_order_id', $upstream)
                ->whereNull('consumed_at')->whereExists(fn ($query) => $query->selectRaw('1')->from('certum_review_inbox as inbox')
                ->where('inbox.source', $source)->where('inbox.local_order_id', $orderId)->where('inbox.status', 'projected')
                ->whereColumn('inbox.origin_id', 'certum_review_hints.origin_id')
                ->whereColumn('inbox.event_id', 'certum_review_hints.event_id')
                ->whereColumn('inbox.application_ref', 'certum_review_hints.application_ref'))
                ->update(['consumed_at' => now('UTC')->format('Y-m-d H:i:s.u'), 'local_order_id' => $orderId]);
            if ($repair && ! $data['has_more']) {
                $query->delete();

                return 'done';
            }
            DB::table('certum_review_cursors')->updateOrInsert(['stream' => $stream], [
                'source' => $source,
                'upstream_order_id' => $upstream,
                'local_order_id' => $orderId,
                'after' => $data['next_after'], 'review_stream' => 2,
                'through' => $data['has_more'] ? $data['through'] : null,
                'checked_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);

            return $data['has_more'] ? 'more' : 'done';
        }, 3);
    }

    private function failed(string $source, int $orderId, int $upstream, int $revision, int $after, ?int $through, ?Response $response, mixed $data): string
    {
        $code = $response?->json('code');
        $legacy = $response?->status() === 200 && in_array($code, [false, 0, 0.0, '0'], true);
        $status = $legacy ? $this->legacyRejection($response) : match ($response?->status()) {
            404, 405 => 'unsupported',
            401 => 'unauthorized',
            403 => 'forbidden',
            429 => 'rate_limited',
            200 => $code === 1 ? 'invalid_page' : 'unavailable',
            default => 'unavailable',
        };
        $retryAfter = $response?->header('Retry-After');
        if ($legacy && $status === 'rate_limited' && $retryAfter === '') {
            $seconds = $response->json('errors.retry_after');
            $retryAfter = is_int($seconds) || is_string($seconds) ? (string) $seconds : null;
        }

        return DB::transaction(function () use ($source, $orderId, $upstream, $revision, $after, $through, $retryAfter, $data, $status) {
            if (! ReviewState::sourceCurrent($source, $revision)) {
                return 'unavailable';
            }
            ReviewCapability::fail($source, $upstream, $status, $retryAfter);
            if ($status === 'invalid_page') {
                ReviewQuarantine::record($source, $orderId, $upstream, $after, $through, null, $data, 'invalid_page');
            }

            return $status === 'unsupported' ? 'unsupported' : 'unavailable';
        }, 3);
    }

    private function legacyRejection(Response $response): string
    {
        if ($response->json('errors.error_code') === ApiErrorCode::RATE_LIMITED) {
            return 'rate_limited';
        }

        return match ($response->json('msg')) {
            'Unauthorized' => 'unauthorized',
            'User is disabled', 'Account is disabled', 'Api token is disabled', 'IP is not allowed' => 'forbidden',
            'IP rate limit exceeded', 'Token rate limit exceeded' => 'rate_limited',
            default => 'upstream_rejected',
        };
    }
}
