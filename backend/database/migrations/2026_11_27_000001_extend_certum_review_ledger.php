<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('certum_review_quarantine')) {
            Schema::create('certum_review_quarantine', function (Blueprint $table) {
                $table->char('fingerprint', 64)->charset('ascii')->primary();
                $table->char('source', 64)->charset('ascii');
                $table->unsignedBigInteger('local_order_id')->index();
                $table->unsignedBigInteger('upstream_order_id');
                $table->unsignedBigInteger('page_after')->nullable();
                $table->unsignedBigInteger('through')->nullable();
                $table->unsignedSmallInteger('item_index')->nullable();
                $table->unsignedBigInteger('upstream_order_seq')->nullable();
                $table->char('item_sha256', 64)->charset('ascii');
                $table->string('reason', 32);
                $table->dateTime('recorded_at', 6);
                $table->dateTime('resolved_at', 6)->nullable();
            });
        }

        if (! Schema::hasTable('certum_review_capabilities')) {
            Schema::create('certum_review_capabilities', function (Blueprint $table) {
                $table->char('source', 64)->charset('ascii');
                $table->unsignedBigInteger('upstream_order_id');
                $table->string('status', 24);
                $table->unsignedSmallInteger('failures')->default(0);
                $table->dateTime('retry_at', 6)->nullable();
                $table->dateTime('verified_at', 6)->nullable();
                $table->primary(['source', 'upstream_order_id']);
            });
        }

        if (! Schema::hasTable('certum_review_callback_slots')) {
            Schema::create('certum_review_callback_slots', function (Blueprint $table) {
                $table->char('slot', 64)->charset('ascii')->primary();
                $table->dateTime('next_at', 6);
            });
        }

        if (! Schema::hasTable('certum_review_source_aliases')) {
            Schema::create('certum_review_source_aliases', function (Blueprint $table) {
                $table->char('old_source', 64)->charset('ascii')->primary();
                $table->char('source', 64)->charset('ascii')->index();
            });
        }

        if (! Schema::hasTable('certum_review_source_changes')) {
            Schema::create('certum_review_source_changes', function (Blueprint $table) {
                $table->id();
                $table->char('old_source', 64)->charset('ascii');
                $table->char('new_source', 64)->charset('ascii');
                $table->string('actor');
                $table->char('fingerprint', 64)->charset('ascii');
                $table->string('result', 32);
                $table->json('counts');
                $table->dateTime('recorded_at', 6);
            });
        }

        if (! Schema::hasColumn('certum_review_state', 'source_revision')) {
            Schema::table('certum_review_state', function (Blueprint $table) {
                $table->unsignedBigInteger('source_revision')->default(0);
            });
        }

        // 逐列判断：上一次执行若在中途中断，重跑时补齐剩下的列。
        if (! Schema::hasColumn('certum_review_notifications', 'next_check_at')) {
            Schema::table('certum_review_notifications', function (Blueprint $table) {
                $table->dateTime('next_check_at', 6)->nullable();
            });
        }

        if (! Schema::hasColumn('certum_review_notifications', 'lookup_attempts')) {
            Schema::table('certum_review_notifications', function (Blueprint $table) {
                $table->unsignedSmallInteger('lookup_attempts')->default(0);
            });
        }

        if (! Schema::hasColumn('certum_review_notifications', 'failure_reason')) {
            Schema::table('certum_review_notifications', function (Blueprint $table) {
                $table->string('failure_reason', 32)->nullable();
            });
        }
    }
};
