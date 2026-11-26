<?php

declare(strict_types=1);

namespace App\Services\Order\Document;

use App\Jobs\PullCertumReviewEvents;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class ReviewHints
{
    public function handle(Request $request, string $endpoint, array $config): JsonResponse
    {
        $source = ReviewSource::identity();
        $sources = array_map('trim', explode(',', ($config['sources'] ?? '') ?: 'default'));
        if ($source === null || ! in_array('default', $sources, true)) {
            return response()->json(['code' => 0], 404);
        }

        $validator = Validator::make($request->isMethod('GET') ? $request->query() : $request->post(), [
            'delivery_key' => 'required|string|size:64|regex:/^[a-f0-9]+$/D',
            ...($request->isMethod('GET') ? [] : [
                'id' => 'required|integer|min:1',
                'origin_id' => 'required|uuid',
                'event_id' => 'required|uuid',
                'application_ref' => 'required|uuid',
            ]),
        ]);
        if ($validator->fails()) {
            return response()->json(['code' => 0, 'errors' => $validator->errors()], 422);
        }
        $input = $validator->validated();
        $key = $input['delivery_key'];
        $identity = ['endpoint' => hash('sha256', $endpoint), 'source' => $source, 'delivery_key_hash' => hash('sha256', $key)];

        if ($request->isMethod('GET')) {
            $receipt = DB::table('certum_review_hints')->useWritePdo()->where($identity)->value('response');

            return $receipt === null
                ? response()->json(['code' => 0], 404)
                : response()->json(json_decode($receipt, true, flags: JSON_THROW_ON_ERROR));
        }
        if ($request->header('Idempotency-Key') !== $key) {
            return response()->json(['code' => 0, 'errors' => ['delivery_key' => ['投递键与请求头不一致']]], 422);
        }

        $upstream = (int) $input['id'];
        $orders = ReviewSource::orders($upstream)->limit(2)->pluck('id');
        $digest = ReviewEvent::hash([$upstream, $input['origin_id'], $input['event_id'], $input['application_ref']]);
        $receipt = ['code' => 1, 'data' => ['delivery_key' => $key, 'status' => 'stored']];

        return DB::transaction(function () use ($identity, $orders, $upstream, $digest, $receipt, $input) {
            $orderId = $orders->count() === 1 ? (int) $orders[0] : null;
            DB::table('certum_review_hints')->insertOrIgnore([
                ...$identity,
                'payload_sha256' => $digest,
                'upstream_order_id' => $upstream,
                'local_order_id' => $orderId,
                'origin_id' => $input['origin_id'],
                'event_id' => $input['event_id'],
                'application_ref' => $input['application_ref'],
                'response' => json_encode($receipt, JSON_THROW_ON_ERROR),
                'received_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
            $stored = DB::table('certum_review_hints')->where($identity)->lockForUpdate()->first();
            if ($stored->payload_sha256 !== $digest) {
                return response()->json(['code' => 0, 'data' => ['reason_code' => 'key_conflict']], 409);
            }
            if ($orderId !== null && ($stored->local_order_id === null || (int) $stored->local_order_id === $orderId)) {
                PullCertumReviewEvents::dispatch($orderId, $upstream)->onQueue(config('queue.names.tasks'))->afterCommit();
            }

            return response()->json(json_decode($stored->response, true, flags: JSON_THROW_ON_ERROR));
        }, 3);
    }
}
