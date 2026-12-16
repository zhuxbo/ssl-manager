<?php

declare(strict_types=1);

namespace App\Services\Notification\Builders;

use App\Models\Order;
use InvalidArgumentException;

final class CertumReviewNotificationBuilder
{
    public static function template(string $type): string
    {
        return match ($type) {
            'accepted' => 'certum_materials_accepted',
            'supplement_required' => 'certum_materials_required',
            'rejected' => 'certum_application_rejected',
            'retracted' => 'certum_review_retracted',
            'validation_email_sent' => 'certum_validation_email_sent',
            'verification_passed' => 'certum_verification_passed',
            default => throw new InvalidArgumentException('不支持的审核通知类型'),
        };
    }

    public function build(Order $order, array $event, string $key): array
    {
        $base = rtrim((string) get_system_setting('site', 'url', '/'), '/');
        $scheme = parse_url($base, PHP_URL_SCHEME);
        if (! in_array($scheme, ['http', 'https'], true)) {
            $base = '';
        }
        if (! str_ends_with((string) parse_url($base, PHP_URL_PATH), '/user')) {
            $base .= '/user';
        }

        return [
            'order_id' => (string) $order->id,
            // 保留 application_ref 供管理员自定义过的旧模板向后兼容
            'application_ref' => $event['application_ref'],
            // review_action 为来自上游的纯文本（已清洗控制符并中和尖括号）；自定义模板应使用转义输出 {{ $review_action }}，勿放入 HTML 属性
            'review_action' => $event['customer_text'],
            'detail_url' => $base.'/order/details/'.$order->id,
            'delivery_key' => $key,
        ];
    }
}
