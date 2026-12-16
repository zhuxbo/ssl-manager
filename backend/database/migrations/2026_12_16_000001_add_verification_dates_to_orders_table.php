<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('orders', 'organization_verified_until')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->dateTime('organization_verified_until')->nullable()->after('contact')->comment('组织验证到期时间');
            });
        }
        if (! Schema::hasColumn('orders', 'applicant_verified_until')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->dateTime('applicant_verified_until')->nullable()->after('organization_verified_until')->comment('联系人验证到期时间');
            });
        }
    }
};
