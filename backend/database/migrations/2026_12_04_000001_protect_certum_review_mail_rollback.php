<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const int MAIL_SEQ_OFFSET = 9007199254740991;

    public function up(): void
    {
        DB::transaction(function () {
            $mailInbox = DB::table('certum_review_inbox')->where('mail_lane', true);
            (clone $mailInbox)->where('seq', '<=', self::MAIL_SEQ_OFFSET)->increment('seq', self::MAIL_SEQ_OFFSET);

            foreach (['unbound', 'waiting'] as $status) {
                (clone $mailInbox)->where('status', $status)
                    ->update(['status' => 'mail_'.$status]);
            }

            $mailDeliveries = DB::table('certum_review_notifications')->whereIn('inbox_id', (clone $mailInbox)->select('id'));
            foreach (['pending' => 'mail_pending', 'waiting_template' => 'mail_wait_template'] as $old => $new) {
                (clone $mailDeliveries)->where('status', $old)->update(['status' => $new]);
            }

            // 前一版无法区分被旧上游推进过的 v2 水位，按根事件去重重读。
            DB::table('certum_review_cursors')->where('review_stream', 2)->delete();
        });
    }

    public function down(): void {}
};
