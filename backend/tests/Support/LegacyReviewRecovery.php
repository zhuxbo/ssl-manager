<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\Cert;
use App\Models\Order;
use App\Services\Order\Document\ReviewDelivery;
use App\Services\Order\Document\ReviewEvent;
use App\Services\Order\Document\ReviewOutbox;
use App\Services\Order\Document\ReviewQuarantine;
use App\Services\Order\Document\ReviewState;
use Illuminate\Support\Facades\DB;
use stdClass;

// 固定 origin/dev 的选行、绑定和投影规则，用于实际执行代码回退后的恢复。
final class LegacyReviewRecovery
{
    public function __construct(private ReviewOutbox $outbox) {}

    public static function claimableDeliveryIds(): array
    {
        return DB::table('certum_review_notifications')
            ->where(fn ($query) => $query->whereNull('next_check_at')->orWhere('next_check_at', '<=', now('UTC')))
            ->where(function ($query) {
                $query->whereIn('status', ['pending', 'waiting_template'])->orWhere(function ($query) {
                    $query->where('status', 'skipped_template_missing')->whereNull('notification_id');
                })->orWhere(function ($query) {
                    $query->whereIn('status', ['sending', 'unknown'])->where('checked_at', '<=', now('UTC')->subMinutes(2))
                        ->where('lookup_attempts', '<', ReviewDelivery::MAX_LOOKUPS)
                        ->where(fn ($sub) => $sub->where('channel', 'callback')->orWhere('status', 'sending'));
                });
            })->pluck('id')->all();
    }

    public function recover(Order $order, string $source, int $upstream, string $instance, ?array $window = null): void
    {
        $sourceScope = DB::table('certum_review_inbox')->where('source', $source)->where('upstream_order_id', $upstream);

        foreach ((clone $sourceScope)->where('status', 'unbound')->cursor() as $row) {
            $event = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
            $binding = $this->binding($order, $source, $upstream, $event, true);
            if ($binding !== null) {
                DB::table('certum_review_inbox')->where('id', $row->id)->where('status', 'unbound')
                    ->update(['status' => 'waiting', 'local_order_id' => $order->id, 'local_cert_id' => $binding->local_cert_id]);
            }
        }

        $scope = $sourceScope->where('local_order_id', $order->id);
        foreach ((clone $scope)->where('status', 'waiting')->orderBy('seq')->cursor() as $row) {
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
                    || ($event['type'] !== 'retracted' && $targetEvent['type'] !== 'supplement_required')) {
                    ReviewQuarantine::record($source, $order->id, $upstream, null, null, null, $event, 'invalid_target');
                    DB::table('certum_review_inbox')->where('id', $row->id)->update(['status' => 'quarantined', 'notify' => false]);

                    continue;
                }
                if ($target->status !== 'projected' || (int) $target->local_cert_id !== (int) $row->local_cert_id) {
                    continue;
                }
            }
            if ($row->seq > 1 && ! $application->where('seq', $row->seq - 1)->where('status', 'projected')->exists()) {
                continue;
            }

            $next = (int) ReviewState::lockedValue('certum_review_order_streams', ['order_id' => $order->id], 'through') + 1;
            DB::table('certum_review_order_streams')->where('order_id', $order->id)->update(['through' => $next]);
            DB::table('certum_review_inbox')->where('id', $row->id)->update([
                'order_seq' => $next, 'status' => 'projected', 'notify' => $window === null && $row->notify,
            ]);
            if ($window === null) {
                $this->outbox->record($order, $row, $event, $instance);
            }
        }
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
