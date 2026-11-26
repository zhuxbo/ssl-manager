<?php

use Database\Seeders\CertumReviewNotificationTemplateSeeder;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        app(CertumReviewNotificationTemplateSeeder::class)->run();
    }

    public function down(): void
    {
        // Existing and customized templates also back historical notifications.
    }
};
