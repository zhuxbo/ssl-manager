<?php

declare(strict_types=1);

namespace App\Services\Order\Document;

use App\Models\Cert;
use App\Models\Order;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use stdClass;

final class ReviewEvent
{
    private const array NOTIFICATION_TYPES = ['accepted', 'supplement_required', 'supplement_resolved', 'rejected', 'retracted'];

    private const int MAIL_NOTICE_MAX_AGE_HOURS = 48;

    private const string SUPPLEMENT_FALLBACK_TEXT = '请登录订单查看补件要求';

    private const array NOTICE_FALLBACK_TEXTS = [
        'validation_email_sent' => 'Certum 已发送验证邮件，请查收并直接回复该邮件完成验证。',
        'verification_passed' => 'Certum 已完成验证，证书即将签发。',
    ];

    public static function fromWire(array $event, int $upstreamOrderId): array
    {
        $event = Validator::make($event, [
            'schema_version' => ['required', Rule::in([1])],
            'order_seq' => 'required|integer|min:1|max:9007199254740991',
            'seq' => 'required|integer|min:1|max:9007199254740991',
            'prior_legacy_seq' => ['required_if:type,validation_email_sent,verification_passed', 'prohibited_unless:type,validation_email_sent,verification_passed', 'integer', 'min:0', 'max:9007199254740991'],
            'order_id' => ['required', 'integer', Rule::in([$upstreamOrderId])],
            'refer_id' => 'present|nullable|string|max:255',
            'origin_id' => 'required|uuid',
            'event_id' => 'required|uuid',
            'application_ref' => 'required|uuid',
            'type' => ['required', Rule::in([
                'accepted', 'supplement_required', 'supplement_resolved', 'rejected', 'retracted',
                ...array_keys(self::NOTICE_FALLBACK_TEXTS),
            ])],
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
        $requiresTarget = in_array($event['type'], ['retracted', 'supplement_resolved'], true);
        $forbidsTarget = isset(self::NOTICE_FALLBACK_TEXTS[$event['type']])
            || in_array($event['type'], ['accepted', 'rejected'], true);
        if (($requiresTarget && $event['target_event_id'] === null)
            || ($event['target_event_id'] !== null && ($forbidsTarget || $event['event_id'] === $event['target_event_id']))
            || ! is_int($event['seq']) || $event['order_id'] !== $upstreamOrderId || $event['schema_version'] !== 1) {
            throw ValidationException::withMessages(['event' => '审核事件标识或目标不合规']);
        }

        return $event;
    }

    public static function safeText(array $event): string
    {
        return match ($event['type']) {
            'accepted' => '已受理',
            'rejected' => '本次证书申请已被拒绝',
            'retracted' => '前次审核通知已撤回',
            'supplement_resolved' => '补件要求已解除',
            default => self::cleanText(
                $event['customer_text'] ?? '',
                self::NOTICE_FALLBACK_TEXTS[$event['type']] ?? self::SUPPLEMENT_FALLBACK_TEXT,
            ),
        };
    }

    private static function cleanText(string $text, string $fallback): string
    {
        $lines = [];

        foreach (explode("\n", $text) as $line) {
            // 与 Gateway ReviewEventFacts::customerText 保持同一字符类：
            // 去除 Cc 中除 U+0009-U+000D 与 U+0085 外的控制字符，以及双向排版控制符（U+061C、U+200E、U+200F、U+202A-U+202E、U+2066-U+2069）；
            // 将 ASCII 尖括号替换为全角形式（< -> ＜、> -> ＞），避免在任意邮件模板中形成 HTML 标签；
            // 再将 Unicode 空白折叠为单个 ASCII 空格。
            $clean = preg_replace('/[\x00-\x08\x0E-\x1F\x7F-\x{0084}\x{0086}-\x{009F}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $line) ?? '';
            $clean = strtr($clean, ['<' => '＜', '>' => '＞']);
            $clean = trim(preg_replace('/[\p{Z}\x09-\x0D\x{0085}]+/u', ' ', $clean) ?? '');

            if ($clean !== '') {
                $lines[] = $clean;
            }
        }

        if ($lines === []) {
            return $fallback;
        }

        return implode("\n", $lines);
    }

    public static function time(string $value): string
    {
        return Carbon::parse($value)->utc()->format('Y-m-d H:i:s.u');
    }

    public static function hash(array $value): string
    {
        return hash('sha256', json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public static function isMailNotice(string $type): bool
    {
        return isset(self::NOTICE_FALLBACK_TEXTS[$type]);
    }

    public static function withinNotificationWindow(array $event): bool
    {
        return ! self::isMailNotice($event['type'])
            || Carbon::parse($event['occurred_at'] ?? $event['observed_at'])->gte(now('UTC')->subHours(self::MAIL_NOTICE_MAX_AGE_HOURS));
    }

    public static function isNotifiableType(string $type): bool
    {
        return isset(self::NOTICE_FALLBACK_TEXTS[$type])
            || in_array($type, self::NOTIFICATION_TYPES, true);
    }

    public static function shouldNotify(Order $order, stdClass $row, array $event): bool
    {
        if ($row->status !== 'projected' || ! $row->notify || $event['historical'] || $row->source !== ReviewSource::identity()) {
            return false;
        }
        $type = $event['type'];
        if (! self::isNotifiableType($type) || ! self::withinNotificationWindow($event)) {
            return false;
        }
        if ($type === 'retracted') {
            return true;
        }
        $cert = Cert::find($row->local_cert_id);
        if (! $cert || $cert->order_id !== $order->id) {
            return false;
        }
        if ($type !== 'rejected' && ($order->latest_cert_id !== $cert->id
            || ! in_array($cert->getRawOriginal('status'), ['processing', 'approving'], true))) {
            return false;
        }
        if ($type === 'rejected' && ! in_array($order->latest_cert_id, [$cert->id, $cert->last_cert_id], true)) {
            return false;
        }

        $notice = isset(self::NOTICE_FALLBACK_TEXTS[$type]);
        $projected = DB::table('certum_review_inbox')->where('local_cert_id', $cert->id)->where('status', 'projected');
        if ($notice) {
            $projected->where([
                'source' => $row->source,
                'origin_id' => $row->origin_id,
                'application_ref' => $row->application_ref,
            ]);
        }
        if ($type === 'validation_email_sent' && (clone $projected)->where('payload->type', 'verification_passed')->exists()) {
            return false;
        }

        $previous = $notice ? ($event['prior_legacy_seq'] ?? 0) : $row->seq;

        return ! $projected->where('seq', '>', $previous)->where(function ($query) use ($row, $type, $notice) {
            $query->where('payload->target_event_id', $row->event_id);
            if ($type === 'supplement_required' || $notice) {
                $query->orWhere('payload->type', 'rejected');
            }
        })->exists();
    }
}
