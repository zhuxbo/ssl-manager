<?php

use Database\Seeders\CertumReviewNotificationTemplateSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('notification_templates')) {
            return;
        }

        app(CertumReviewNotificationTemplateSeeder::class)->upgradeUnmodifiedLegacyDefaults();
    }
};
