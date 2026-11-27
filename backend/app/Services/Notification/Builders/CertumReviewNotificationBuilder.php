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
            'supplement_required' => 'certum_materials_required',
            'rejected' => 'certum_application_rejected',
            'retracted' => 'certum_review_retracted',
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

        return [
            'order_id' => (string) $order->id,
            // 保留 application_ref 供管理员自定义过的旧模板向后兼容
            'application_ref' => $event['application_ref'],
            'review_action' => $event['customer_text'],
            'detail_url' => $base.'/order/details/'.$order->id,
            'delivery_key' => $key,
        ];
    }

    /**
     * 生成仅用于模板渲染期的安全变量覆盖（不写入 notifications.data）。
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function renderOverrides(array $data): array
    {
        if (! array_key_exists('review_action', $data)) {
            return [];
        }

        $raw = $data['review_action'];
        $safe = $raw instanceof CertumReviewText
            ? $raw
            : new CertumReviewText(is_scalar($raw) ? (string) $raw : '');

        return [
            'review_action' => $safe,
            'review_action_lines' => $safe->lines(),
        ];
    }

    /**
     * 组装传给 Blade 模板渲染的数据，将事件文本替换为单次转义安全对象。
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function renderData(array $data): array
    {
        return array_merge($data, self::renderOverrides($data));
    }
}
