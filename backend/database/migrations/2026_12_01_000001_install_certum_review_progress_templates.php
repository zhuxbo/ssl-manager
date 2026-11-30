<?php

use Database\Seeders\CertumReviewNotificationTemplateSeeder;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        app(CertumReviewNotificationTemplateSeeder::class)->installProgressTemplates();
    }
};
