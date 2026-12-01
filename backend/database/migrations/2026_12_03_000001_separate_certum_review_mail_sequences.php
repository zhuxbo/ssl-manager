<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $changes = [];
        if (! Schema::hasColumn('certum_review_inbox', 'mail_lane')) {
            $changes[] = 'ADD mail_lane TINYINT(1) NOT NULL DEFAULT 0';
        }
        if (! Schema::hasColumn('certum_review_inbox', 'merged_seq')) {
            $changes[] = 'ADD merged_seq BIGINT UNSIGNED NULL';
        }
        if (Schema::hasIndex('certum_review_inbox', 'certum_review_application_seq')) {
            $changes[] = 'DROP INDEX certum_review_application_seq';
        }
        if (! Schema::hasIndex('certum_review_inbox', 'certum_review_lane_seq', 'unique')) {
            $changes[] = 'ADD UNIQUE KEY certum_review_lane_seq (origin_id, application_ref, mail_lane, seq)';
        }
        if ($changes !== []) {
            DB::statement('ALTER TABLE certum_review_inbox '.implode(', ', $changes));
        }
        if (! Schema::hasColumn('certum_review_order_streams', 'mail_count')) {
            Schema::table('certum_review_order_streams', function (Blueprint $table) {
                $table->unsignedBigInteger('mail_count')->default(0);
            });
        }
        if (! Schema::hasColumn('certum_review_cursors', 'review_stream')) {
            Schema::table('certum_review_cursors', function (Blueprint $table) {
                $table->unsignedTinyInteger('review_stream')->default(1);
            });
        }
        if (! Schema::hasColumn('certum_review_quarantine', 'review_stream')) {
            Schema::table('certum_review_quarantine', function (Blueprint $table) {
                $table->unsignedTinyInteger('review_stream')->default(1);
            });
        }
        if (! Schema::hasTable('certum_review_mail_readers')) {
            Schema::create('certum_review_mail_readers', function (Blueprint $table) {
                $table->char('reader', 64)->primary();
            });
        }
    }

    public function down(): void
    {
        $table = 'certum_review_inbox';
        if (Schema::hasColumn($table, 'mail_lane') && DB::table($table)->where('mail_lane', true)->exists()) {
            throw new RuntimeException('仍有邮件审核事件，无法恢复旧版申请序号约束。');
        }
        $changes = [];
        if (Schema::hasIndex($table, 'certum_review_lane_seq')) {
            $changes[] = 'DROP INDEX certum_review_lane_seq';
        }
        if (! Schema::hasIndex($table, 'certum_review_application_seq')) {
            $changes[] = 'ADD UNIQUE KEY certum_review_application_seq (origin_id, application_ref, seq)';
        }
        foreach (['mail_lane', 'merged_seq'] as $column) {
            if (Schema::hasColumn($table, $column)) {
                $changes[] = "DROP COLUMN $column";
            }
        }
        if ($changes !== []) {
            DB::statement('ALTER TABLE certum_review_inbox '.implode(', ', $changes));
        }
        if (Schema::hasColumn('certum_review_order_streams', 'mail_count')) {
            Schema::table('certum_review_order_streams', function (Blueprint $table) {
                $table->dropColumn('mail_count');
            });
        }
        if (Schema::hasColumn('certum_review_cursors', 'review_stream')) {
            Schema::table('certum_review_cursors', function (Blueprint $table) {
                $table->dropColumn('review_stream');
            });
        }
        if (Schema::hasColumn('certum_review_quarantine', 'review_stream')) {
            Schema::table('certum_review_quarantine', function (Blueprint $table) {
                $table->dropColumn('review_stream');
            });
        }
        Schema::dropIfExists('certum_review_mail_readers');
    }
};
