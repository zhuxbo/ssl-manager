<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Models\NotificationTemplate;
use Database\Seeders\CertumReviewNotificationTemplateSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;
use PDOException;
use Tests\TestCase;

/**
 * 并发回归：模板升级迁移在事务内加行锁（lockForUpdate）后再读、比对与更新，
 * 避免与后台同时保存自定义模板发生丢失更新。
 *
 * 本用例刻意不启用 RefreshDatabase，使用真实已提交行与第二条独立 MySQL 连接，
 * 直接验证 InnoDB 行锁对「迁移读取 → 写回」窗口内并发后台保存的互斥序列化效果。
 */
class CertumReviewTemplateUpgradeConcurrencyTest extends TestCase
{
    public function test_migration_locks_template_row_and_prevents_overwriting_concurrent_admin_save(): void
    {
        if (! Schema::hasTable('notification_templates')) {
            $this->artisan('migrate');
        }

        $code = 'certum_materials_required';
        $original = DB::table('notification_templates')->where('code', $code)->first();

        $customContent = '<p>并发保存的自定义正文：订单 {{ $order_id }}（{{ $application_ref }}）</p>';
        $customVariables = ['order_id', 'application_ref', 'review_action', 'detail_url', 'custom_note'];

        $config = config('database.connections.'.config('database.default'));
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=%s',
            $config['host'],
            $config['port'] ?? 3306,
            $config['database'],
            $config['charset'] ?? 'utf8mb4',
        );

        try {
            // 准备已提交的旧默认值记录，供第二条独立 MySQL 连接可见
            NotificationTemplate::where('code', $code)->delete();
            $template = NotificationTemplate::create([
                'code' => $code,
                'name' => '证书申请需要补件',
                'content' => CertumReviewNotificationTemplateSeeder::LEGACY_DEFAULT_CONTENT,
                'variables' => CertumReviewNotificationTemplateSeeder::LEGACY_DEFAULT_VARIABLES,
                'status' => 1,
            ]);
            $templateId = $template->id;

            $secondPdo = new PDO($dsn, (string) $config['username'], (string) ($config['password'] ?? ''), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            $secondPdo->exec('SET SESSION innodb_lock_wait_timeout = 1');

            // 场景 1：迁移已在事务内 lockForUpdate 读取旧默认值、尚未写回时，第二条连接模拟后台保存。
            // 后台更新必须被迁移持有的行锁阻塞（不能在读与写之间插队后被覆盖），迁移提交后再保存即可保留自定义内容。
            $selectUsedLock = false;
            $concurrentUpdateBlocked = false;
            $interleavedAttempted = false;

            DB::listen(function ($query) use (
                $code,
                $templateId,
                $customContent,
                $customVariables,
                $secondPdo,
                &$selectUsedLock,
                &$concurrentUpdateBlocked,
                &$interleavedAttempted,
            ): void {
                if ($interleavedAttempted) {
                    return;
                }
                if (! str_contains($query->sql, 'notification_templates') || ! str_starts_with(strtolower(trim($query->sql)), 'select')) {
                    return;
                }
                if (! in_array($code, $query->bindings, true)) {
                    return;
                }

                $interleavedAttempted = true;
                $selectUsedLock = str_contains(strtolower($query->sql), 'for update');

                $stmt = $secondPdo->prepare('UPDATE notification_templates SET content = ?, variables = ? WHERE id = ?');
                try {
                    $stmt->execute([
                        base64_encode($customContent),
                        json_encode($customVariables, JSON_THROW_ON_ERROR),
                        $templateId,
                    ]);
                } catch (PDOException $e) {
                    // MySQL 1205 = Lock wait timeout exceeded，证明迁移正持有该行排他锁
                    $concurrentUpdateBlocked = str_contains($e->getMessage(), '1205') || ($e->errorInfo[1] ?? null) === 1205;
                }
            });

            $migration = require database_path('migrations/2026_11_27_000004_update_certum_review_templates.php');
            $migration->up();

            $this->assertTrue($interleavedAttempted, '迁移必须执行模板查询');
            $this->assertTrue($selectUsedLock, '迁移必须在事务内对单条模板加 FOR UPDATE 行锁');
            $this->assertTrue($concurrentUpdateBlocked, '并发后台保存必须在迁移持锁期间被阻塞，不能在读与写之间插队');

            // 迁移提交释放行锁后，后台保存得以执行，自定义正文与变量列表被完整持久化
            $stmt = $secondPdo->prepare('UPDATE notification_templates SET content = ?, variables = ? WHERE id = ?');
            $stmt->execute([
                base64_encode($customContent),
                json_encode($customVariables, JSON_THROW_ON_ERROR),
                $templateId,
            ]);

            // 场景 2：后台已先提交自定义正文后，再次执行迁移（重跑/迟到迁移）读取到自定义内容并原样保留
            $migration->up();

            $reloaded = NotificationTemplate::findOrFail($templateId);
            $this->assertSame($customContent, $reloaded->content);
            $this->assertSame($customVariables, $reloaded->variables);
        } finally {
            DB::table('notification_templates')->where('code', $code)->delete();
            if ($original !== null) {
                DB::table('notification_templates')->insert((array) $original);
            }
        }
    }
}
