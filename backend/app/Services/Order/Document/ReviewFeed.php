<?php

declare(strict_types=1);

namespace App\Services\Order\Document;

use App\Jobs\PullCertumReviewEvents;
use App\Models\Callback;
use App\Models\Order;
use App\Models\Scopes\UserScope;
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
            'review_stream' => 'sometimes|required|in:2',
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
            if (! ReviewCapability::verified($capability)) {
                if (! ReviewCapability::deferred($capability)) {
                    PullCertumReviewEvents::probe($order->id, $upstream, $source);
                }
                if ($capability?->status === 'unsupported') {
                    return $this->notFound();
                }

                return response()->json(['code' => 0, 'data' => ['reason_code' => 'capability_unverified']], 503, ['Retry-After' => '30']);
            }
        }

        $instance = ReviewState::instanceId();
        $after = (int) ($query['after'] ?? 0);
        $limit = (int) ($query['limit'] ?? 50);
        $merged = isset($query['review_stream']);
        $stream = DB::table('certum_review_order_streams')->useWritePdo()->where('order_id', $order->id)->first();
        $top = (int) ($stream->through ?? 0) + ($merged ? (int) ($stream->mail_count ?? 0) : 0);
        if (ReviewQuarantine::hasLegacyMailPosition($order->id)) {
            return response()->json(['code' => 0, 'data' => ['reason_code' => 'merged_sequence_conflict']], 409);
        }
        $position = $merged ? self::mergedPosition($order->id, (int) ($stream->mail_count ?? 0)) : 'inbox.order_seq';
        $through = (int) ($query['through'] ?? $top);
        if ($through > $top || $after > $through) {
            return response()->json(['code' => 0, 'errors' => ['through' => ['水位超出订单流范围']]], 422);
        }

        $endpoint = Callback::withoutGlobalScope(UserScope::class)->where('user_id', $userId)->where('status', 1)->value('url');
        ReviewMailReader::remember($userId, $endpoint, $merged);
        $rows = DB::table('certum_review_inbox as inbox')->useWritePdo()
            ->join('certum_review_bindings as binding', function ($join) {
                $join->on('binding.local_cert_id', '=', 'inbox.local_cert_id')
                    ->on('binding.source', '=', 'inbox.source')->on('binding.application_ref', '=', 'inbox.application_ref');
            })
            ->where('inbox.local_order_id', $order->id)->where('inbox.status', 'projected')
            ->whereBetween(DB::raw($position), [$after + 1, $through])
            ->when($application !== null, fn ($q) => $q->where('inbox.application_ref', $application))
            ->orderByRaw($position)->limit($limit + 1)
            ->select(['inbox.*', 'binding.downstream_refer_id'])->selectRaw("$position AS feed_position")->get();
        $hasMore = $rows->count() > $limit;
        $items = $rows->take($limit)->map(function ($row) use ($order, $instance, $merged) {
            $event = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
            $event['order_id'] = $order->id;
            $event['order_seq'] = (int) $row->feed_position;
            if ($merged && ! $row->mail_lane) {
                $event['legacy_order_seq'] = (int) $row->order_seq;
            }
            $event['refer_id'] = $row->downstream_refer_id;
            $event['via'][] = $instance;
            $event['notify'] = ReviewEvent::shouldNotify($order, $row, $event);

            return $event;
        });

        return response()->json(['code' => 1, 'data' => [
            ...($merged ? ['review_stream' => 2] : []),
            'through' => $through,
            'next_after' => $hasMore ? $items->last()['order_seq'] : $through,
            'has_more' => $hasMore,
            'items' => $items->all(),
        ]]);
    }

    public static function mergedPosition(int $orderId, int $mailCount): string
    {
        $position = 'inbox.order_seq';
        if ($mailCount > 0) {
            $firstMail = DB::table('certum_review_inbox')->useWritePdo()->where('local_order_id', $orderId)
                ->where('mail_lane', true)->min('merged_seq');
            $fallback = $firstMail === null ? 'inbox.order_seq' : sprintf(
                'IF(inbox.order_seq >= %d, inbox.order_seq + %d, inbox.order_seq)', $firstMail, $mailCount,
            );
            $position = "COALESCE(inbox.merged_seq, $fallback)";
        }

        return $position;
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['code' => 0, 'data' => ['reason_code' => 'not_found']], 404);
    }
}
