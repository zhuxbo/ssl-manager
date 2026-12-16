<?php

declare(strict_types=1);

namespace App\Services\Backup;

use Illuminate\Support\Facades\File;
use RuntimeException;

final class CosRestorePreparation
{
    public function __construct(
        private readonly BackupService $backups,
        private readonly CosBackupUploader $cos,
        private readonly DatabaseOperationMutex $mutex,
    ) {}

    public function prepare(string $id, string $key, callable $onDownloaded, bool $forDownload = false): string
    {
        $this->backups->ensureDirectory();
        $base = $this->backups->basePath();
        $stage = $base.'/.cos-restore-'.bin2hex(random_bytes(16));
        if (! @mkdir($stage, 0700)) {
            throw new RuntimeException('无法创建 COS 恢复暂存目录');
        }

        $lock = @fopen($stage.'/.lock', 'x');
        try {
            if ($lock === false || ! flock($lock, LOCK_EX)) {
                throw new RuntimeException('无法锁定 COS 恢复暂存目录');
            }
            $original = $this->cos->downloadBackup($id, $key, $stage, allowMissingSchema: $forDownload);
            $onDownloaded();
            $artifact = (new BackupArtifactInspector($stage))->inspect($original);
            $sha = $artifact['integrity']['sha256'];
            $schemaPath = $artifact['schema_path'];
            if ($schemaPath === null && ! $forDownload) {
                throw new RuntimeException('COS 备份缺少可用的 Schema');
            }
            $schemaSha = $schemaPath === null ? '' : hash_file('sha256', $schemaPath);
            if ($schemaSha === false) {
                throw new RuntimeException('无法读取 COS 备份 Schema');
            }

            // 同一云端对象和内容重复准备时复用本地副本，内容变化则使用新的备份 ID。
            $digest = hash('sha256', $id.$sha.$schemaSha);
            $suffix = strtr(substr($digest, 0, 32), '0123456789abcdef', 'abcdefghijklmnop');
            $backupId = 'backup_cos_'.$suffix.'_'.substr($original, -15);
            if (! $this->mutex->acquire()) {
                throw new RuntimeException('已有备份或恢复任务在执行，请稍后再试');
            }

            try {
                $this->publish($base.'/'.$backupId, $artifact['sql_path'], $schemaPath, $sha, $schemaSha);
            } finally {
                $this->mutex->release();
            }

            return $backupId;
        } finally {
            try {
                File::deleteDirectory($stage);
            } finally {
                if (is_resource($lock)) {
                    fclose($lock);
                }
            }
        }
    }

    private function publish(string $stem, string $sql, ?string $schema, string $sha, string $schemaSha): void
    {
        $sqlTarget = $stem.'.sql.gz';
        $schemaTarget = $stem.'.schema.json';
        if (is_link($sqlTarget) || is_link($schemaTarget)) {
            throw new RuntimeException('本地恢复副本路径异常');
        }
        $sameSchema = $schema === null
            ? ! file_exists($schemaTarget)
            : is_file($schemaTarget) && hash_file('sha256', $schemaTarget) === $schemaSha;
        if (file_exists($sqlTarget)) {
            if (is_file($sqlTarget) && $sameSchema && hash_file('sha256', $sqlTarget) === $sha) {
                return;
            }
            throw new RuntimeException('本地恢复副本内容冲突');
        }

        $publishedSchema = false;
        if (file_exists($schemaTarget)) {
            if (! $sameSchema) {
                throw new RuntimeException('本地恢复副本 Schema 冲突');
            }
        } elseif ($schema !== null) {
            if (! @rename($schema, $schemaTarget)) {
                throw new RuntimeException('无法保存本地恢复 Schema');
            }
            $publishedSchema = true;
        }

        if (! @rename($sql, $sqlTarget)) {
            if ($publishedSchema) {
                @unlink($schemaTarget);
            }
            throw new RuntimeException('无法保存本地恢复 SQL');
        }
    }
}
