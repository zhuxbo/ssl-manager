<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\Order\Document\ReviewEvent;
use App\Services\Order\Document\ReviewSource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use stdClass;

final class CertumReviewTimelineController
{
    public function user(Request $request, int $id): JsonResponse
    {
        return $this->show($request, $id, false);
    }

    public function admin(Request $request, int $id): JsonResponse
    {
        return $this->show($request, $id, true);
    }

    private function show(Request $request, int $id, bool $admin): JsonResponse
    {
        $order = Order::with('product')->findOrFail($id);
        if (! ReviewSource::supports($order)) {
            return response()->json(['code' => 1, 'data' => [
                'items' => [],
                'application_earliest_times' => new stdClass,
                'next_after' => null,
            ]]);
        }
        $params = $request->validate(['after' => 'sometimes|required|integer|min:0']);
        $rows = DB::table('certum_review_inbox')->where('local_order_id', $order->id)->where('status', 'projected')
            ->where('order_seq', '>', $params['after'] ?? 0)->orderBy('order_seq')->limit(51)->get();
        $page = $rows->take(50);
        $delivery = $admin ? DB::table('certum_review_notifications')->whereIn('inbox_id', $page->pluck('id'))
            ->get(['inbox_id', 'channel', 'status', 'created_at', 'checked_at'])->groupBy('inbox_id') : collect();

        $changes = DB::table('certum_review_inbox')->where('local_order_id', $order->id)->where('status', 'projected')
            ->whereIn('payload->target_event_id', $page->pluck('event_id'))
            ->get(['origin_id', 'application_ref', 'payload'])
            ->groupBy(fn ($change) => json_decode($change->payload, true, flags: JSON_THROW_ON_ERROR)['target_event_id']);

        $items = $page->map(function ($row) use ($order, $admin, $delivery, $changes) {
            $event = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
            $types = $changes->get($row->event_id, collect())
                ->filter(fn ($change) => $change->origin_id === $row->origin_id && $change->application_ref === $row->application_ref)
                ->map(fn ($change) => json_decode($change->payload, true, flags: JSON_THROW_ON_ERROR)['type']);
            $state = match (true) {
                $types->contains('supplement_required') => 'superseded',
                $types->contains('supplement_resolved') => 'resolved',
                $types->contains('retracted') => 'retracted',
                default => null,
            };
            $view = [
                'event_id' => $row->event_id,
                'application_ref' => $row->application_ref,
                'current' => (int) $row->local_cert_id === $order->latest_cert_id,
                'type' => $event['type'],
                'state' => $state,
                'target_event_id' => $event['target_event_id'],
                'time' => $event['occurred_at'] ?? $event['observed_at'],
                'historical' => $event['historical'],
                'customer_text' => $event['customer_text'],
            ];
            if ($admin) {
                $view['channels'] = $delivery->get($row->id, []);
            }

            return $view;
        });

        $applicationRefs = $page->pluck('application_ref')->unique()->values();
        $earliestTimes = [];
        if ($applicationRefs->isNotEmpty()) {
            $earliestUtc = [];
            $applicationRows = DB::table('certum_review_inbox')
                ->where('local_order_id', $order->id)
                ->where('status', 'projected')
                ->whereIn('application_ref', $applicationRefs)
                ->get(['application_ref', 'payload']);

            foreach ($applicationRows as $applicationRow) {
                $event = json_decode($applicationRow->payload, true, flags: JSON_THROW_ON_ERROR);
                $rawTime = $event['occurred_at'] ?? $event['observed_at'] ?? null;
                if (! is_string($rawTime) || $rawTime === '') {
                    continue;
                }
                $normalized = ReviewEvent::time($rawTime);
                $ref = $applicationRow->application_ref;
                if (! isset($earliestUtc[$ref]) || $normalized < $earliestUtc[$ref]) {
                    $earliestUtc[$ref] = $normalized;
                    $earliestTimes[$ref] = $rawTime;
                }
            }
        }

        $health = $admin ? [
            'isolated' => DB::table('certum_review_quarantine')->where('local_order_id', $order->id)->whereNull('resolved_at')->count(),
            'waiting' => DB::table('certum_review_inbox')->where('local_order_id', $order->id)->whereIn('status', ['waiting', 'unbound'])->count(),
        ] : null;

        return response()->json(['code' => 1, 'data' => [
            'items' => $items,
            'application_earliest_times' => $earliestTimes === [] ? new stdClass : $earliestTimes,
            ...($admin ? ['health' => $health] : []),
            'next_after' => $rows->count() > 50 ? (int) $page->last()->order_seq : null,
        ]]);
    }
}
