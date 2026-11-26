<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Contracts\ProvidesNotificationTemplateDefaults;
use App\Models\NotificationTemplate;
use Illuminate\Database\Seeder;

final class CertumReviewNotificationTemplateSeeder extends Seeder implements ProvidesNotificationTemplateDefaults
{
    public function notificationTemplateDefaults(): array
    {
        $templates = [
            'certum_materials_required' => '证书申请需要补件',
            'certum_application_rejected' => '证书申请已被拒绝',
            'certum_review_retracted' => '证书审核通知已撤回',
        ];

        $defaults = [];
        foreach ($templates as $code => $name) {
            $defaults[] = [
                'code' => $code,
                'name' => $name,
                'content' => <<<'BLADE'
                    <p>订单 {{ $order_id }}（申请 {{ $application_ref }}）</p>
                    <p>{{ $review_action }}</p>
                    <p><a href="{{ $detail_url }}">登录查看订单详情</a></p>
                    BLADE,
                'variables' => ['order_id', 'application_ref', 'review_action', 'detail_url'],
                'status' => 1,
            ];
        }

        return $defaults;
    }

    public function run(): void
    {
        foreach ($this->notificationTemplateDefaults() as $template) {
            NotificationTemplate::firstOrCreate(['code' => $template['code']], $template);
        }
    }
}
