<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Assert;

// 固定 ssl-manager origin/dev 的分页、线格式及同申请前序投影规则。
final class LegacyReviewConsumer
{
    private const int MAX_INTEGER = 9007199254740991;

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

    private array $applications = [];

    private array $events = [];

    public function __construct(private string $instance = 'cb914420-966b-4474-bfc9-59d32cabf30e') {}

    public function consume(string $json, int $after, ?int $through, int $orderId): array
    {
        Assert::assertIsArray(json_decode($json, flags: JSON_THROW_ON_ERROR)->data->items);
        $page = json_decode($json, true, flags: JSON_THROW_ON_ERROR)['data'];
        Assert::assertTrue(self::valid($page, $after, $through));
        $issues = [];
        foreach ($page['items'] as $raw) {
            $event = self::fromWire($raw, $orderId);
            $origin = $event['origin_id'];
            $via = $event['via'];
            if ($via[0] !== $origin || count($via) >= 32 || count($via) !== count(array_unique($via)) || in_array($this->instance, $via, true)) {
                $issues[] = 'invalid_route';

                continue;
            }
            $application = &$this->applications[$origin][$event['application_ref']];
            $seq = $event['seq'];
            if (isset($application[$seq]) && $application[$seq] !== $event['event_id']) {
                $issues[] = 'sequence_conflict';

                continue;
            }
            $application[$seq] = $event['event_id'];
            $this->events[$origin][$event['event_id']] ??= $event + ['status' => 'waiting'];
        }
        foreach ($this->events as $origin => &$events) {
            uasort($events, static fn ($a, $b) => $a['seq'] <=> $b['seq']);
            foreach ($events as &$event) {
                if ($event['status'] !== 'waiting') {
                    continue;
                }
                if ($event['target_event_id'] !== null) {
                    $target = $events[$event['target_event_id']] ?? null;
                    if ($target === null) {
                        continue;
                    }
                    if ($target['application_ref'] !== $event['application_ref'] || $target['seq'] >= $event['seq']
                        || ($event['type'] !== 'retracted' && $target['type'] !== 'supplement_required')) {
                        $issues[] = 'invalid_target';
                        $event['status'] = 'quarantined';

                        continue;
                    }
                    if ($target['status'] !== 'projected') {
                        continue;
                    }
                }
                $previous = $this->applications[$origin][$event['application_ref']][$event['seq'] - 1] ?? null;
                if ($event['seq'] === 1 || ($events[$previous]['status'] ?? null) === 'projected') {
                    $event['status'] = 'projected';
                }
            }
            unset($event);
        }

        return $issues;
    }

    public function projected(array $event): bool
    {
        return ($this->events[$event['origin_id']][$event['event_id']]['status'] ?? null) === 'projected';
    }

    private static function fromWire(array $event, int $upstreamOrderId): array
    {
        $event = Validator::make($event, [
            'schema_version' => ['required', Rule::in([1])],
            'order_seq' => 'required|integer|min:1|max:9007199254740991',
            'seq' => 'required|integer|min:1|max:9007199254740991',
            'order_id' => ['required', 'integer', Rule::in([$upstreamOrderId])],
            'refer_id' => 'present|nullable|string|max:255',
            'origin_id' => 'required|uuid',
            'event_id' => 'required|uuid',
            'application_ref' => 'required|uuid',
            'type' => ['required', Rule::in(['accepted', 'supplement_required', 'supplement_resolved', 'rejected', 'retracted'])],
            'target_event_id' => 'present|nullable|uuid',
            'occurred_at' => 'present|nullable|date',
            'observed_at' => 'required|date',
            'recorded_at' => 'required|date',
            'historical' => 'required|boolean:strict',
            'notify' => 'required|boolean:strict',
            'customer_text' => 'present|nullable|string|max:2000',
            'via' => 'required|array|list',
            'via.*' => 'required|uuid',
        ])->validate();

        foreach (['origin_id', 'event_id', 'application_ref', 'target_event_id'] as $field) {
            $event[$field] = $event[$field] === null ? null : strtolower($event[$field]);
        }

        $event['via'] = array_map('strtolower', $event['via']);
        $requiresTarget = in_array($event['type'], ['retracted', 'supplement_resolved'], true);
        if (($requiresTarget && $event['target_event_id'] === null)
            || ($event['target_event_id'] !== null && ($event['event_id'] === $event['target_event_id']
                || in_array($event['type'], ['accepted', 'rejected'], true)))
            || ! is_int($event['seq']) || $event['order_id'] !== $upstreamOrderId || $event['schema_version'] !== 1) {
            throw ValidationException::withMessages(['event' => '审核事件标识或目标不合规']);
        }

        return $event;
    }
}
