<?php

declare(strict_types=1);

namespace App\Services\Order\Document;

use App\Jobs\PullCertumReviewEvents;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class ReviewFeed
{
    public function response(Request $request, int $userId): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'order_id' => 'required|integer|min:1|max:9007199254740991',
            'after' => 'sometimes|required|integer|min:0|max:9007199254740991',
            'through' => 'sometimes|required|integer|min:0|max:9007199254740991',
            'limit' => 'sometimes|required|integer|min:1|max:100',
            'application_ref' => 'sometimes|required|uuid',
        ]);
        if ($validator->fails()) {
            return response()->json(['code' => 0, 'errors' => $validator->errors()], 422);
        }
        $query = $validator->validated();
        $order = Order::with('product')->where('user_id', $userId)->find($query['order_id']);
        if (! $order instanceof Order || ! ReviewSource::supports($order)) {
            return $this->notFound();
        }

        $application = isset($query['application_ref']) ? strtolower($query['application_ref']) : null;
        if ($application !== null && ! DB::table('certum_review_bindings')->useWritePdo()->where('local_order_id', $order->id)
            ->where('application_ref', $application)->exists()) {
            return $this->notFound();
        }

        $source = ReviewSource::identity();
        $upstream = ReviewSource::upstreamOrderId($order->latestCert?->api_id);
        if (! ReviewSource::bound($order->id)) {
            if ($source === null || $upstream === null) {
                return $this->notFound();
            }
            $capability = ReviewCapability::status($source, $upstream);
            if ($capability?->verified_at === null) {
                if ($capability?->status === 'unsupported' && ReviewCapability::deferred($capability)) {
                    return $this->notFound();
                }
                if (! ReviewCapability::deferred($capability)) {
                    PullCertumReviewEvents::probe($order->id, $upstream, $source);
                }

                return response()->json(['code' => 0, 'data' => ['reason_code' => 'capability_unverified']], 503, ['Retry-After' => '30']);
            }
        }

        $instance = ReviewState::instanceId();
        $after = (int) ($query['after'] ?? 0);
        $limit = (int) ($query['limit'] ?? 50);
        $top = (int) DB::table('certum_review_order_streams')->useWritePdo()->where('order_id', $order->id)->value('through');
        $through = (int) ($query['through'] ?? $top);
        if ($through > $top || $after > $through) {
            return response()->json(['code' => 0, 'errors' => ['through' => ['水位超出订单流范围']]], 422);
        }

        $rows = DB::table('certum_review_inbox as inbox')->useWritePdo()
            ->join('certum_review_bindings as binding', function ($join) {
                $join->on('binding.local_cert_id', '=', 'inbox.local_cert_id')
                    ->on('binding.source', '=', 'inbox.source')->on('binding.application_ref', '=', 'inbox.application_ref');
            })
            ->where('inbox.local_order_id', $order->id)->where('inbox.status', 'projected')
            ->where('inbox.order_seq', '>', $after)->where('inbox.order_seq', '<=', $through)
            ->when($application !== null, fn ($q) => $q->where('inbox.application_ref', $application))
            ->orderBy('inbox.order_seq')->limit($limit + 1)
            ->get(['inbox.*', 'binding.downstream_refer_id']);
        $hasMore = $rows->count() > $limit;
        $items = $rows->take($limit)->map(function ($row) use ($order, $instance) {
            $event = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
            $event['order_id'] = $order->id;
            $event['order_seq'] = (int) $row->order_seq;
            $event['refer_id'] = $row->downstream_refer_id;
            $event['via'][] = $instance;
            $event['notify'] = ReviewEvent::shouldNotify($order, $row, $event);

            return $event;
        });

        return response()->json(['code' => 1, 'data' => [
            'through' => $through,
            'next_after' => $hasMore ? $items->last()['order_seq'] : $through,
            'has_more' => $hasMore,
            'items' => $items->all(),
        ]]);
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['code' => 0, 'data' => ['reason_code' => 'not_found']], 404);
    }
}
