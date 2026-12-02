<?php

use Illuminate\Support\Facades\Schema;

/**
 * 回归测试：Certum 审核账本结构迁移必须能重复执行，并能从中途中断处续跑。
 *
 * MySQL 的建表语句不在事务里：迁移在第 N 张表之后中断时，前面的表已经存在而迁移未记账，
 * 重跑必须跳过已有的表、补齐剩下的表。迁移不写 down，回退代码不得删除事件与投递记录。
 */
function certumReviewLedgerMigration(): object
{
    return require database_path('migrations/2026_11_26_000001_create_certum_review_ledger.php');
}

test('certum review ledger migration can run again on a complete schema', function () {
    $migration = certumReviewLedgerMigration();
    $migration->up();

    expect(method_exists($migration, 'down'))->toBeFalse();
    expect(Schema::hasTable('certum_review_inbox'))->toBeTrue();
    expect(Schema::hasTable('certum_review_capabilities'))->toBeTrue();
    expect(Schema::hasTable('certum_review_mail_readers'))->toBeTrue();
    expect(Schema::hasColumn('certum_review_state', 'source_revision'))->toBeTrue();
    expect(Schema::hasColumns('certum_review_inbox', ['mail_lane', 'merged_seq']))->toBeTrue();
    expect(Schema::hasIndex('certum_review_inbox', 'certum_review_lane_seq', 'unique'))->toBeTrue();
    expect(Schema::hasColumn('certum_review_order_streams', 'mail_count'))->toBeTrue();
    expect(Schema::hasColumn('certum_review_cursors', 'review_stream'))->toBeTrue();
    expect(Schema::hasColumn('certum_review_quarantine', 'review_stream'))->toBeTrue();
    expect(Schema::hasColumns('certum_review_notifications', ['next_check_at', 'lookup_attempts', 'failure_reason']))->toBeTrue();
});

test('certum review ledger migration resumes after an interrupted run', function () {
    $migration = certumReviewLedgerMigration();
    Schema::drop('certum_review_order_streams');
    Schema::drop('certum_review_capabilities');
    Schema::drop('certum_review_mail_readers');

    try {
        $migration->up();
    } finally {
        // 断言失败时也把结构补回去，避免影响同一测试库里的其它用例。
        $migration->up();
    }

    expect(Schema::hasTable('certum_review_order_streams'))->toBeTrue();
    expect(Schema::hasColumn('certum_review_order_streams', 'mail_count'))->toBeTrue();
    expect(Schema::hasTable('certum_review_capabilities'))->toBeTrue();
    expect(Schema::hasTable('certum_review_mail_readers'))->toBeTrue();
});
