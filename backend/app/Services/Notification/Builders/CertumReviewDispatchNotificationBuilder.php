<?php

declare(strict_types=1);

namespace App\Services\Notification\Builders;

use App\Models\NotificationTemplate;
use App\Services\Notification\DTOs\NotificationIntent;
use App\Services\Notification\DTOs\NotificationPayload;
use Illuminate\Database\Eloquent\Model;

/**
 * Certum 审核通知的重发与后台测试发送 Builder。
 *
 * 持久化到 notifications.data 的载荷保持普通字符串原文；
 * 渲染期使用 CertumReviewText 包装事件文本并渲染安全 HTML，经 transient._meta.content
 * 交给邮件通道发送（发送后由 NotificationJob 还原，绝不写入 notifications.data）。
 */
final class CertumReviewDispatchNotificationBuilder implements NotificationBuilderInterface
{
    public function build(NotificationIntent $intent, Model $notifiable): NotificationPayload
    {
        $data = $intent->context;
        $meta = is_array($data['_meta'] ?? null) ? $data['_meta'] : [];
        unset($meta['content']);
        if ($meta !== []) {
            $data['_meta'] = $meta;
        } else {
            unset($data['_meta']);
        }

        $transient = [];
        $template = NotificationTemplate::where('code', $intent->code)->first();
        if ($template instanceof NotificationTemplate) {
            $transient['_meta'] = array_merge($meta, [
                'subject' => $meta['subject'] ?? $template->name,
                'content' => $template->render(CertumReviewNotificationBuilder::renderData($data)),
            ]);
        }

        return new NotificationPayload($data, $transient);
    }
}
