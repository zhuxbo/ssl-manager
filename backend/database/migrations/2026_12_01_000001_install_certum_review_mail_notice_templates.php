<?php

use App\Models\NotificationTemplate;
use Database\Seeders\CertumReviewNotificationTemplateSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const array TEMPLATE_CODES = [
        'certum_validation_email_sent',
        'certum_verification_passed',
    ];

    public function up(): void
    {
        app(CertumReviewNotificationTemplateSeeder::class)->run(self::TEMPLATE_CODES);
    }

    public function down(): void
    {
        foreach (app(CertumReviewNotificationTemplateSeeder::class)->notificationTemplateDefaults() as $default) {
            if (! in_array($default['code'], self::TEMPLATE_CODES, true)) {
                continue;
            }

            DB::transaction(function () use ($default): void {
                $template = NotificationTemplate::where('code', $default['code'])->lockForUpdate()->first();
                if ($template !== null
                    && $template->code === $default['code']
                    && $template->getAttribute('content') === $default['content']
                    && $template->name === $default['name']
                    && $template->variables === $default['variables']
                    && $template->status === $default['status']
                    && $template->getAttribute('example') === null
                    && ! $template->notifications()->exists()) {
                    $template->delete();
                }
            }, 3);
        }
    }
};
