<?php

use Database\Seeders\CertumReviewNotificationTemplateSeeder;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        app(CertumReviewNotificationTemplateSeeder::class)->run([
            'certum_validation_email_sent',
            'certum_verification_passed',
        ]);
    }
};
