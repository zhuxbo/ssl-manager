<?php

use App\Services\Order\Document\ReviewSourceRebind;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        app(ReviewSourceRebind::class)->initialize();
    }
};
