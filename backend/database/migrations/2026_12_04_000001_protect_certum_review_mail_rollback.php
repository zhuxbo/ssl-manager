<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            foreach (['unbound', 'waiting'] as $status) {
                DB::table('certum_review_inbox')->where('mail_lane', true)->where('status', $status)
                    ->update(['status' => 'mail_'.$status]);
            }
            // 前一版无法区分被旧上游推进过的 v2 水位，按根事件去重重读。
            DB::table('certum_review_cursors')->where('review_stream', 2)->delete();
        });
    }

    public function down(): void {}
};
