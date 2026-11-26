<?php

declare(strict_types=1);

namespace App\Services\Order\Document;

use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class ReviewFeed
{
    public function response(Request $request, int $userId): JsonResponse
    {
        abort_unless(ReviewState::enabled(), 404);

        $validator = Validator::make($request->query(), [
            'order_id' => 'required|integer|min:1',
            'after' => 'sometimes|required|integer|min:0',
            'through' => 'sometimes|required|integer|min:0',
            'limit' => 'sometimes|required|integer|min:1|max:100',
            'application_ref' => 'sometimes|required|uuid',
        ]);
        if ($validator->fails()) {
            return response()->json(['code' => 0, 'errors' => $validator->errors()], 422);
        }
        $query = $validator->validated();
        $order = Order::with('product')->where('user_id', $userId)->find($query['order_id']);
        abort_unless($order instanceof Order && ReviewSource::supports($order), 404);

        $state = ReviewState::activate();
        $after = (int) ($query['after'] ?? 0);
        $limit = (int) ($query['limit'] ?? 50);
        $top = (int) DB::table('certum_review_order_streams')->useWritePdo()->where('order_id', $order->id)->value('through');
        $through = (int) ($query['through'] ?? $top);
        if ($through > $top || $after > $through) {
            return response()->json(['code' => 0, 'errors' => ['through' => ['水位超出订单流范围']]], 422);
        }

        $rows = DB::table('certum_review_inbox as inbox')->useWritePdo()
            ->join('certum_review_bindings as binding', 'binding.local_cert_id', '=', 'inbox.local_cert_id')
            ->where('inbox.local_order_id', $order->id)->where('inbox.status', 'projected')
            ->where('inbox.order_seq', '>', $after)->where('inbox.order_seq', '<=', $through)
            ->when(isset($query['application_ref']), fn ($q) => $q->where('inbox.application_ref', $query['application_ref']))
            ->orderBy('inbox.order_seq')->limit($limit + 1)
            ->get(['inbox.*', 'binding.downstream_refer_id']);
        $hasMore = $rows->count() > $limit;
        $items = $rows->take($limit)->map(function ($row) use ($order, $state) {
            $event = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
            $event['order_id'] = $order->id;
            $event['order_seq'] = (int) $row->order_seq;
            $event['refer_id'] = $row->downstream_refer_id;
            $event['via'][] = $state->instance_id;
            $event['notify'] = (bool) $row->notify && ! $event['historical']
                && ReviewEvent::time($event['occurred_at'] ?? $event['observed_at']) >= $state->enabled_at
                && ReviewEvent::time($event['recorded_at']) >= $state->enabled_at;

            return $event;
        });

        return response()->json(['code' => 1, 'data' => [
            'through' => $through,
            'next_after' => $hasMore ? $items->last()['order_seq'] : $through,
            'has_more' => $hasMore,
            'items' => $items->all(),
        ]]);
    }
}
