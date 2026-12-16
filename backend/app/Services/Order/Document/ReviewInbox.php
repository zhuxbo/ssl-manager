<?php

declare(strict_types=1);

namespace App\Services\Order\Document;

use App\Models\Cert;
use App\Models\Order;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use stdClass;

final class ReviewInbox
{
    public function __construct(private ReviewOutbox $outbox) {}

    // Called with the order row locked. Replays preserve the existing mapping and projection.
    public function store(Order $order, string $source, int $upstream, array $event, string $instance, string $connectedAt, bool $historical): void
    {
        $event['notify'] = $event['notify'] && ReviewEvent::isNotifiableType($event['type'])
            && ReviewEvent::withinNotificationWindow($event);
        $mail = ReviewEvent::isMailNotice($event['type']);
        $unbound = $mail ? 'mail_unbound' : 'unbound';
        $waiting = $mail ? 'mail_waiting' : 'waiting';
        $identity = Arr::only($event, ['origin_id', 'event_id']);
        $via = $event['via'];
        $validRoute = $via[0] === $event['origin_id']
            && count($via) < 32
            && count($via) === count(array_unique($via))
            && ! in_array($instance, $via, true);
        $digest = ReviewEvent::hash(Arr::except($event, ['order_seq', 'order_id', 'refer_id', 'via', 'notify']));
        $row = DB::table('certum_review_inbox')->where($identity);
        $existing = (clone $row)->lockForUpdate()->first();
        if ($existing !== null && ($existing->source !== $source || (int) $existing->upstream_order_id !== $upstream)) {
            ReviewQuarantine::record($source, $order->id, $upstream, null, null, null, $event, 'root_scope_conflict');

            return;
        }
        $binding = $this->binding($order, $source, $upstream, $event, $validRoute
            && ($existing === null || $existing->payload_sha256 === $digest));
        if ($existing !== null) {
            $sameOrder = (int) $existing->local_order_id === $order->id;
            $canBind = $existing->status === $unbound && $binding !== null && $validRoute && $existing->payload_sha256 === $digest;
            if (! $sameOrder && ! $canBind) {
                return;
            }
            if (! $validRoute || $existing->payload_sha256 !== $digest
                || ($existing->local_cert_id !== null && (int) $existing->local_cert_id !== (int) ($binding->local_cert_id ?? 0))) {
                ReviewQuarantine::record($source, $order->id, $upstream, null, null, null, $event, 'root_body_conflict');
                $row->update(['status' => 'quarantined', 'notify' => false]);
            } elseif ($canBind) {
                $row->update([
                    'local_order_id' => $order->id, 'local_cert_id' => $binding->local_cert_id, 'status' => $waiting,
                ]);
            }
            if (! $event['notify']) {
                $row->update(['notify' => false]);
            }

            return;
        }

        if (! $validRoute) {
            ReviewQuarantine::record($source, $order->id, $upstream, null, null, null, $event, 'invalid_route');

            return;
        }

        // 实时起点防的是接入时才发现的旧积压；上游专门为这条事件发来的已鉴权回调，证明它是此刻送达的实时事件。
        $notify = $event['notify'] && ! $event['historical'] && ! $historical;
        if ($notify) {
            $notify = (ReviewEvent::time($event['occurred_at'] ?? $event['observed_at']) >= $connectedAt
                && ReviewEvent::time($event['recorded_at']) >= $connectedAt)
                || DB::table('certum_review_hints')->where([
                    'source' => $source, 'upstream_order_id' => $upstream, 'origin_id' => $event['origin_id'],
                    'event_id' => $event['event_id'], 'application_ref' => $event['application_ref'],
                ])->exists();
        }
        $payload = $event;
        $payload['customer_text'] = ReviewEvent::safeText($event);
        $inserted = DB::table('certum_review_inbox')->insertOrIgnore([
            ...$identity,
            'application_ref' => $event['application_ref'],
            // 协议序号最多 2^53-1。邮件保留载荷原值，本地唯一键避开旧版前序查询。
            'seq' => $event['seq'] + ($mail ? ReviewPage::MAX_INTEGER : 0), 'mail_lane' => $mail,
            'source' => $source,
            'upstream_order_id' => $upstream,
            'local_order_id' => $order->id,
            'local_cert_id' => $binding->local_cert_id ?? null,
            'payload_sha256' => $digest,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'status' => $binding === null ? $unbound : $waiting,
            'notify' => $notify,
            'received_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);
        if ($inserted === 0) {
            ReviewQuarantine::record($source, $order->id, $upstream, null, null, null, $event, 'sequence_conflict');
        }
    }

    public function recover(Order $order, string $source, int $upstream, string $instance, ?array $window = null): void
    {
        if (ReviewQuarantine::hasLegacyMailPosition($order->id, record: true)) {
            return;
        }
        $sourceScope = DB::table('certum_review_inbox')->where('source', $source)->where('upstream_order_id', $upstream);

        foreach ((clone $sourceScope)->whereIn('status', ['unbound', 'mail_unbound'])->cursor() as $row) {
            $event = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
            $binding = $this->binding($order, $source, $upstream, $event, true);
            if ($binding !== null) {
                DB::table('certum_review_inbox')->where('id', $row->id)->where('status', $row->status)
                    ->update(['status' => $row->mail_lane ? 'mail_waiting' : 'waiting', 'local_order_id' => $order->id, 'local_cert_id' => $binding->local_cert_id]);
            }
        }

        $scope = $sourceScope->where('local_order_id', $order->id);
        // 旧版回滚期间只推进 through。新投影前先固定这段旧事件的合并编号。
        $numbered = DB::table('certum_review_inbox')->where('local_order_id', $order->id);
        $firstMail = (clone $numbered)->where('mail_lane', true)->min('merged_seq');
        if ($firstMail !== null) {
            $mailCount = (int) DB::table('certum_review_order_streams')->where('order_id', $order->id)->value('mail_count');
            $numbered->where('mail_lane', false)->whereNull('merged_seq')->where('order_seq', '>=', $firstMail)
                ->update(['merged_seq' => DB::raw('order_seq + '.$mailCount)]);
        }
        $waiting = (clone $scope)->whereIn('status', ['waiting', 'mail_waiting']);
        $pending = (clone $waiting)->where('mail_lane', true)->exists()
            ? $waiting->orderByRaw("CAST(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.order_seq')) AS UNSIGNED)")
            : $waiting;
        do {
            $progress = false;
            $gap = false;
            foreach ((clone $pending)->orderBy('seq')->cursor() as $row) {
                $application = (clone $scope)->where('origin_id', $row->origin_id)->where('application_ref', $row->application_ref);
                $event = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
                $eventTime = $window === null ? null : ReviewEvent::time($event['occurred_at'] ?? $event['observed_at']);
                if ($window !== null && ($eventTime < $window[0] || $eventTime >= $window[1])) {
                    continue;
                }
                if ($event['target_event_id'] !== null) {
                    $target = DB::table('certum_review_inbox')->where('origin_id', $row->origin_id)
                        ->where('event_id', $event['target_event_id'])->first();
                    if ($target === null) {
                        continue;
                    }
                    $targetEvent = json_decode($target->payload, true, flags: JSON_THROW_ON_ERROR);
                    if ($target->source !== $source || (int) $target->upstream_order_id !== $upstream
                        || $target->application_ref !== $row->application_ref || $target->seq >= $row->seq
                        || ReviewEvent::isMailNotice($targetEvent['type'])
                        || ($event['type'] !== 'retracted' && $targetEvent['type'] !== 'supplement_required')) {
                        ReviewQuarantine::record($source, $order->id, $upstream, null, null, null, $event, 'invalid_target');
                        DB::table('certum_review_inbox')->where('id', $row->id)->update(['status' => 'quarantined', 'notify' => false]);

                        continue;
                    }
                    if ($target->status !== 'projected' || (int) $target->local_cert_id !== (int) $row->local_cert_id) {
                        $gap = true;

                        continue;
                    }
                }
                if ($event['seq'] > 1 && ! $application->where('mail_lane', $row->mail_lane)->where('seq', $row->seq - 1)->where('status', 'projected')->exists()) {
                    $gap = true;

                    continue;
                }

                $progress = true;
                $counter = $row->mail_lane ? 'mail_count' : 'through';
                ReviewState::lockedValue('certum_review_order_streams', ['order_id' => $order->id], $counter);
                $stream = DB::table('certum_review_order_streams')->where('order_id', $order->id);
                $stream->increment($counter);
                $position = $stream->firstOrFail();
                DB::table('certum_review_inbox')->where('id', $row->id)->update([
                    'order_seq' => $row->mail_lane ? null : $position->through, 'merged_seq' => $position->through + $position->mail_count, 'status' => 'projected', 'notify' => $window === null && $row->notify,
                ]);
                if ($window === null) {
                    $row->status = 'projected';
                    $this->outbox->record($order, $row, $event, $instance);
                }
            }
        } while ($gap && $progress);
    }

    private function binding(Order $order, string $source, int $upstream, array $event, bool $validRoute): ?stdClass
    {
        if (! $validRoute) {
            return null;
        }
        $identity = ['source' => $source, 'upstream_order_id' => $upstream, 'application_ref' => $event['application_ref']];
        $binding = DB::table('certum_review_bindings')->where($identity)->first();
        if ($binding !== null) {
            return (int) $binding->local_order_id === $order->id && $binding->origin_id === $event['origin_id']
                && ($event['refer_id'] === null || $binding->upstream_refer_id === $event['refer_id']) ? $binding : null;
        }
        if ($event['refer_id'] === null || $event['refer_id'] === '') {
            return null;
        }

        $matches = Cert::where('order_id', $order->id)->where('api_id', (string) $upstream)
            ->where('refer_id', $event['refer_id'])->limit(2)->get();
        if ($matches->count() !== 1 || $matches[0]->refer_id !== $event['refer_id']) {
            return null;
        }

        $cert = $matches[0];
        DB::table('certum_review_bindings')->insertOrIgnore([
            ...$identity,
            'origin_id' => $event['origin_id'],
            'local_order_id' => $order->id,
            'local_cert_id' => $cert->id,
            'upstream_refer_id' => $cert->refer_id,
            'downstream_refer_id' => $cert->channel === 'api' && ($cert->params['refer_id'] ?? null) === $cert->refer_id
                ? $cert->refer_id : null,
        ]);

        return DB::table('certum_review_bindings')->where($identity)->where('local_cert_id', $cert->id)
            ->where('origin_id', $event['origin_id'])->first();
    }
}
