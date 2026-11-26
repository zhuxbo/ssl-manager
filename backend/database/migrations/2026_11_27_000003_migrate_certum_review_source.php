<?php

use App\Services\Order\Document\ReviewSourceRebind;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        app(ReviewSourceRebind::class)->initialize();
    }

    public function down(): void
    {
        // Source aliases and delivery receipts remain valid after a rollback.
    }
};
