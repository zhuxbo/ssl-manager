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
        return [...$this->originalTemplateDefaults(), ...$this->progressTemplateDefaults()];
    }

    private function originalTemplateDefaults(): array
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
        ];
    }

    private function progressTemplateDefaults(): array
    {
        return [
            [
                'code' => 'certum_materials_accepted',
                'name' => '订单材料已审核并提交 CA',
                'content' => <<<'BLADE'
                    <p>您的订单 {{ $order_id }} 的申请材料已审核通过并提交 CA，请留意 CA 的后续通知。</p>
                    <p><a href="{{ $detail_url }}">查看订单详情</a></p>
                    BLADE,
                'variables' => ['order_id', 'detail_url'],
                'status' => 1,
            ],
            [
                'code' => 'certum_supplement_resolved',
                'name' => '补充材料已审核并提交 CA',
                'content' => <<<'BLADE'
                    <p>您为订单 {{ $order_id }} 补充的材料已审核通过并提交 CA。</p>
                    <p><a href="{{ $detail_url }}">查看订单详情</a></p>
                    BLADE,
                'variables' => ['order_id', 'detail_url'],
                'status' => 1,
            ],
        ];
    }

    public function run(): void
    {
        // DatabaseSeeder 调用此方法时也会安装进度模板，重复执行不会覆盖已有模板。
        $this->install($this->notificationTemplateDefaults());
    }

    public function installProgressTemplates(): void
    {
        $this->install($this->progressTemplateDefaults());
    }

    private function install(array $templates): void
    {
        foreach ($templates as $template) {
            NotificationTemplate::firstOrCreate(['code' => $template['code']], $template);
        }
    }
}
