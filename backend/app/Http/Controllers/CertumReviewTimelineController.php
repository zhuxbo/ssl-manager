<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\Order\Document\ReviewSource;
use App\Services\Order\Document\ReviewState;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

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
        if (! ReviewState::enabled()) {
            return response()->json(['code' => 1, 'data' => ['items' => [], 'next_after' => null]]);
        }

        $order = Order::with('product')->findOrFail($id);
        if (! ReviewSource::supports($order)) {
            return response()->json(['code' => 1, 'data' => ['items' => [], 'next_after' => null]]);
        }
        $params = $request->validate(['after' => 'sometimes|required|integer|min:0']);
        $rows = DB::table('certum_review_inbox')->where('local_order_id', $order->id)->where('status', 'projected')
            ->where('order_seq', '>', $params['after'] ?? 0)->orderBy('order_seq')->limit(51)->get();
        $page = $rows->take(50);
        $delivery = $admin ? DB::table('certum_review_notifications')->whereIn('inbox_id', $page->pluck('id'))
            ->get(['inbox_id', 'channel', 'status', 'created_at', 'checked_at'])->groupBy('inbox_id') : collect();

        $items = $page->map(function ($row) use ($order, $admin, $delivery) {
            $event = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
            $view = [
                'event_id' => $row->event_id,
                'application_ref' => $row->application_ref,
                'current' => (int) $row->local_cert_id === $order->latest_cert_id,
                'type' => $event['type'],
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

        return response()->json(['code' => 1, 'data' => [
            'items' => $items,
            'next_after' => $rows->count() > 50 ? (int) $page->last()->order_seq : null,
        ]]);
    }
}
