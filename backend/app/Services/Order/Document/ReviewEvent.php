<?php

declare(strict_types=1);

namespace App\Services\Order\Document;

use App\Models\Cert;
use App\Models\Order;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use stdClass;

final class ReviewEvent
{
    public static function fromWire(array $event, int $upstreamOrderId): array
    {
        $event = Validator::make($event, [
            'schema_version' => ['required', Rule::in([1])],
            'order_seq' => 'required|integer|min:1',
            'seq' => 'required|integer|min:1',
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

        return $event;
    }

    public static function safeText(array $event): string
    {
        return match ($event['type']) {
            'accepted' => '本次证书申请已受理',
            'rejected' => '本次证书申请已被拒绝',
            'retracted' => '前次审核通知已撤回',
            'supplement_resolved' => '本轮补件要求已解除',
            default => preg_match('/\A请补(?:交|正)(?:地址证明|身份证明|营业执照|授权书|手持证件照|企业登记截图|公共事业账单)[。]?\z/u', $event['customer_text'] ?? '') === 1
                ? $event['customer_text']
                : '请登录订单查看补件要求',
        };
    }

    public static function time(string $value): string
    {
        return Carbon::parse($value)->utc()->format('Y-m-d H:i:s.u');
    }

    public static function hash(array $value): string
    {
        return hash('sha256', json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public static function shouldNotify(Order $order, stdClass $row, array $event, stdClass $state): bool
    {
        if ($row->status !== 'projected' || ! $row->notify || $event['historical']
            || self::time($event['occurred_at'] ?? $event['observed_at']) < $state->enabled_at
            || self::time($event['recorded_at']) < $state->enabled_at) {
            return false;
        }
        if (! in_array($event['type'], ['supplement_required', 'rejected', 'retracted'], true)) {
            return false;
        }
        if ($event['type'] === 'retracted') {
            return true;
        }
        $cert = Cert::find($row->local_cert_id);
        if (! $cert || $cert->order_id !== $order->id) {
            return false;
        }
        if ($event['type'] === 'supplement_required' && ($order->latest_cert_id !== $cert->id
            || ! in_array($cert->getRawOriginal('status'), ['processing', 'approving'], true))) {
            return false;
        }
        if ($event['type'] === 'rejected' && ! in_array($order->latest_cert_id, [$cert->id, $cert->last_cert_id], true)) {
            return false;
        }

        return ! DB::table('certum_review_inbox')->where('local_cert_id', $cert->id)->where('status', 'projected')
            ->where('seq', '>', $row->seq)->where(function ($query) use ($row, $event) {
                $query->where('payload->target_event_id', $row->event_id);
                if ($event['type'] === 'supplement_required') {
                    $query->orWhere('payload->type', 'rejected');
                }
            })->exists();
    }
}
