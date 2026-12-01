<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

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
