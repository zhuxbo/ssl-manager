<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * 回归测试：Certum 审核账本的两个结构迁移必须能重复执行，并能从中途中断处续跑。
 *
 * MySQL 的建表语句不在事务里：迁移在第 N 张表之后中断时，前面的表已经存在而迁移未记账，
 * 重跑必须跳过已有的表、补齐剩下的表和列。迁移不写 down，回退代码不得删除事件与投递记录。
 */
function certumReviewLedgerMigrations(): array
{
    return [
        require database_path('migrations/2026_11_26_000001_create_certum_review_ledger.php'),
        require database_path('migrations/2026_11_27_000001_extend_certum_review_ledger.php'),
    ];
}

test('邮件回退保护补齐旧序号和待发投递且可重复执行', function () {
    $offset = 9007199254740991;
    $origin = (string) Str::uuid();
    $application = (string) Str::uuid();
    $now = now();
    $cases = [
        [true, 1, $offset + 1, 'mail', 'pending', 'mail_pending'],
        [true, $offset, 2 * $offset, 'mail', 'waiting_template', 'mail_wait_template'],
        [true, 2, $offset + 2, 'callback', 'pending', 'mail_pending'],
        [true, $offset + 3, $offset + 3, 'mail', 'mail_pending', 'mail_pending'],
        [true, $offset + 4, $offset + 4, 'mail', 'unknown', 'unknown'],
        [false, 1, 1, 'mail', 'pending', 'pending'],
        [false, 2, 2, 'mail', 'waiting_template', 'waiting_template'],
    ];
    $expected = [];
    foreach ($cases as [$mailLane, $seq, $expectedSeq, $channel, $status, $expectedStatus]) {
        $event = (string) Str::uuid();
        $inboxId = DB::table('certum_review_inbox')->insertGetId([
            'origin_id' => $origin,
            'event_id' => $event,
            'application_ref' => $application,
            'seq' => $seq,
            'mail_lane' => $mailLane,
            'source' => str_repeat('a', 64),
            'upstream_order_id' => 1,
            'local_order_id' => 1,
            'payload_sha256' => hash('sha256', '{}'),
            'payload' => '{}',
            'status' => 'projected',
            'notify' => true,
            'received_at' => $now,
        ]);
        $deliveryId = DB::table('certum_review_notifications')->insertGetId([
            'inbox_id' => $inboxId,
            'origin_id' => $origin,
            'event_id' => $event,
            'user_id' => 1,
            'channel' => $channel,
            'status' => $status,
            'created_at' => $now,
        ]);
        $expected[] = [$inboxId, $expectedSeq, $deliveryId, $expectedStatus];
    }

    $migration = require database_path('migrations/2026_12_04_000001_protect_certum_review_mail_rollback.php');
    for ($run = 0; $run < 2; $run++) {
        $migration->up();
        foreach ($expected as [$inboxId, $seq, $deliveryId, $status]) {
            expect((string) DB::table('certum_review_inbox')->where('id', $inboxId)->value('seq'))->toBe((string) $seq);
            $this->assertDatabaseHas('certum_review_notifications', ['id' => $deliveryId, 'status' => $status]);
        }
    }
});

test('certum review ledger migrations can run again on a complete schema', function () {
    foreach (certumReviewLedgerMigrations() as $migration) {
        $migration->up();
        expect(method_exists($migration, 'down'))->toBeFalse();
    }

    expect(Schema::hasTable('certum_review_inbox'))->toBeTrue();
    expect(Schema::hasColumn('certum_review_state', 'source_revision'))->toBeTrue();
});

test('certum review ledger migrations resume after an interrupted run', function () {
    Schema::drop('certum_review_order_streams');
    Schema::drop('certum_review_capabilities');
    Schema::table('certum_review_notifications', function (Blueprint $table) {
        $table->dropColumn(['lookup_attempts', 'failure_reason']);
    });

    try {
        foreach (certumReviewLedgerMigrations() as $migration) {
            $migration->up();
        }
    } finally {
        // 断言失败时也把结构补回去，避免影响同一测试库里的其它用例。
        foreach (certumReviewLedgerMigrations() as $migration) {
            $migration->up();
        }
    }

    expect(Schema::hasTable('certum_review_order_streams'))->toBeTrue();
    expect(Schema::hasTable('certum_review_capabilities'))->toBeTrue();
    expect(Schema::hasColumns('certum_review_notifications', ['next_check_at', 'lookup_attempts', 'failure_reason']))->toBeTrue();
});

test('邮件分流列与新唯一索引已存在时仍会清除旧唯一索引', function () {
    $inbox = 'certum_review_inbox';
    Schema::table($inbox, function (Blueprint $table) {
        $table->unique(['origin_id', 'application_ref', 'seq'], 'certum_review_application_seq');
    });
    $migration = require database_path('migrations/2026_12_03_000001_separate_certum_review_mail_sequences.php');
    $migration->up();
    $migration->up();
    expect(Schema::hasIndex($inbox, 'certum_review_application_seq'))->toBeFalse()
        ->and(Schema::hasIndex($inbox, 'certum_review_lane_seq', 'unique'))->toBeTrue();
});
