<?php

use Database\Seeders\CertumReviewNotificationTemplateSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        app(CertumReviewNotificationTemplateSeeder::class)->installProgressTemplates();

        DB::table('certum_review_inbox')
            ->where('status', 'projected')
            ->where('notify', true)
            ->whereIn('payload->type', ['accepted', 'supplement_resolved'])
            ->update(['notify' => false]);
    }
};
