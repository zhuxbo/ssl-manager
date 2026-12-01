<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Contracts\ProvidesNotificationTemplateDefaults;
use App\Models\NotificationTemplate;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class CertumReviewNotificationTemplateSeeder extends Seeder implements ProvidesNotificationTemplateDefaults
{
    public const string LEGACY_DEFAULT_CONTENT = <<<'BLADE'
        <p>订单 {{ $order_id }}（申请 {{ $application_ref }}）</p>
        <p>{{ $review_action }}</p>
        <p><a href="{{ $detail_url }}">登录查看订单详情</a></p>
        BLADE;

    /** @var array<int, string> */
    public const array LEGACY_DEFAULT_VARIABLES = [
        'order_id',
        'application_ref',
        'review_action',
        'detail_url',
    ];

    private const array LEGACY_TEMPLATE_CODES = [
        'certum_materials_required',
        'certum_application_rejected',
        'certum_review_retracted',
    ];

    public function notificationTemplateDefaults(): array
    {
        // review_action 为来自上游的纯文本：自定义模板应使用转义输出（{{ $review_action }}），不要放入 HTML 属性中。
        $materialsContent = <<<'BLADE'
            <p>订单 {{ $order_id }} 的证书申请需要补充以下材料：</p>
            <p>@foreach(preg_split('/\r\n|\r|\n/', (string) ($review_action ?? '')) ?: [] as $line)@if(!$loop->first)<br>@endif{{ $line }}@endforeach</p>
            <p><a href="{{ $detail_url }}">查看订单详情</a></p>
            BLADE;

        $noticeContent = <<<'BLADE'
            <p>订单 {{ $order_id }}</p>
            <p>{{ $review_action }}</p>
            <p><a href="{{ $detail_url }}">查看订单详情</a></p>
            BLADE;

        $variables = ['order_id', 'review_action', 'detail_url'];

        return [
            [
                'code' => 'certum_materials_required',
                'name' => '证书申请需要补件',
                'content' => $materialsContent,
                'variables' => $variables,
                'status' => 1,
            ],
            [
                'code' => 'certum_application_rejected',
                'name' => '证书申请已被拒绝',
                'content' => $noticeContent,
                'variables' => $variables,
                'status' => 1,
            ],
            [
                'code' => 'certum_review_retracted',
                'name' => '证书审核通知已撤回',
                'content' => $noticeContent,
                'variables' => $variables,
                'status' => 1,
            ],
            [
                'code' => 'certum_validation_email_sent',
                'name' => '证书验证邮件已发送',
                'content' => $noticeContent,
                'variables' => $variables,
                'status' => 1,
            ],
            [
                'code' => 'certum_verification_passed',
                'name' => '证书验证已通过',
                'content' => $noticeContent,
                'variables' => $variables,
                'status' => 1,
            ],
        ];
    }

    public function run(?array $codes = null): void
    {
        foreach ($this->notificationTemplateDefaults() as $template) {
            if ($codes === null || in_array($template['code'], $codes, true)) {
                NotificationTemplate::firstOrCreate(['code' => $template['code']], $template);
            }
        }
    }

    /**
     * 仅升级内容仍与旧默认值完全一致的已安装模板，避免覆盖管理员自定义内容。
     * 每条模板在独立事务内加行锁后读取、比对并更新，使判断与写入绑定到同一版本。
     */
    public function upgradeUnmodifiedLegacyDefaults(): void
    {
        foreach ($this->notificationTemplateDefaults() as $default) {
            if (! in_array($default['code'], self::LEGACY_TEMPLATE_CODES, true)) {
                continue;
            }
            DB::transaction(function () use ($default): void {
                $template = NotificationTemplate::query()
                    ->where('code', $default['code'])
                    ->lockForUpdate()
                    ->first();
                if (! $template instanceof NotificationTemplate) {
                    return;
                }
                if ($template->content !== self::LEGACY_DEFAULT_CONTENT) {
                    return;
                }

                $updates = ['content' => $default['content']];
                if ($template->variables === self::LEGACY_DEFAULT_VARIABLES) {
                    $updates['variables'] = $default['variables'];
                }
                $template->update($updates);
            }, 3);
        }
    }
}
