<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\Order\Document\ReviewEvent;
use App\Services\Order\Document\ReviewFeed;
use App\Services\Order\Document\ReviewQuarantine;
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
        if (ReviewQuarantine::hasLegacyMailPosition($id)) {
            return response()->json(['code' => 0, 'data' => ['reason_code' => 'merged_sequence_conflict']], 409);
        }
        $mailCount = (int) DB::table('certum_review_order_streams')->where('order_id', $id)->value('mail_count');
        $position = ReviewFeed::mergedPosition($id, $mailCount);
        $rows = DB::table('certum_review_inbox as inbox')->where('local_order_id', $order->id)->where('status', 'projected')
            ->selectRaw("inbox.*, $position AS feed_position")->whereRaw("$position > ?", [$params['after'] ?? 0])->orderByRaw($position)->limit(51)->get();
        $page = $rows->take(50);
        $delivery = $admin ? DB::table('certum_review_notifications')->whereIn('inbox_id', $page->pluck('id'))
            ->get(['inbox_id', 'channel', 'status', 'created_at', 'checked_at'])->each(function ($channel) {
                $channel->status = match ($channel->status) {
                    'mail_pending' => 'pending',
                    'mail_wait_template' => 'waiting_template',
                    default => $channel->status,
                };
            })->groupBy('inbox_id') : collect();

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
                ...match ($event['type']) {
                    'validation_email_sent' => ['label' => '验证邮件已发送'],
                    'verification_passed' => ['label' => '验证已通过'],
                    default => [],
                },
                'state' => $state,
                'target_event_id' => $event['target_event_id'],
                'time' => $event['occurred_at'] ?? $event['observed_at'],
                'historical' => $event['historical'],
                'customer_text' => $event['type'] === 'accepted' ? '材料已审核并提交 CA' : $event['customer_text'],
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
            // 只在数据库内提取 occurred_at / observed_at 标量时间并去重，不读取完整 payload 正文；
            // 因上游时间字符串可能混用时区偏移或微秒精度，取回后再按 UTC 微秒精确比较最小值。
            // 回退口径与条目的 `occurred_at ?? observed_at` 一致：仅在发生时间缺失或为 JSON null 时取观察时间；
            // 空字符串不回退，由下方循环跳过，避免组标题出现任何条目都未展示的日期。
            $displayTimeSql = "COALESCE(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.occurred_at')), 'null'), NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.observed_at')), 'null'))";
            $applicationRows = DB::table('certum_review_inbox')
                ->where('local_order_id', $order->id)
                ->where('status', 'projected')
                ->whereIn('application_ref', $applicationRefs)
                ->select('application_ref')
                ->selectRaw($displayTimeSql.' as display_time')
                ->distinct()
                ->cursor();

            foreach ($applicationRows as $applicationRow) {
                $rawTime = $applicationRow->display_time;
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
            'waiting' => DB::table('certum_review_inbox')->where('local_order_id', $order->id)->whereIn('status', ['waiting', 'unbound', 'mail_waiting', 'mail_unbound'])->count(),
        ] : null;

        return response()->json(['code' => 1, 'data' => [
            'items' => $items,
            'application_earliest_times' => $earliestTimes === [] ? new stdClass : $earliestTimes,
            ...($admin ? ['health' => $health] : []),
            'next_after' => $rows->count() > 50 ? (int) $page->last()->feed_position : null,
        ]]);
    }
}
