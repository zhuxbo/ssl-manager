<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Backup\BackupMetadataFactory;
use App\Services\Backup\BackupService;
use App\Services\Backup\BackupSettings;
use App\Services\Backup\CosBackupUploader;
use App\Services\Backup\DatabaseOperationMutex;
use App\Services\Backup\MysqlToolchainChecker;
use App\Services\Backup\PipelineResult;
use App\Services\Notification\SystemAlert;
use App\Services\Upgrade\DatabaseStructureService;
use Aws\Exception\AwsException;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Console\Command\Command as CommandAlias;
use Throwable;

class BackupCommand extends Command
{
    public const COS_UPLOAD_FAILED = 3;

    public const LOCAL_CLEANUP_FAILED = 4;

    protected $signature = 'schedule:backup
 {--keep= : 本地保留天数，0 跳过本地过期清理，默认读取 DB_BACKUP_KEEP_DAYS}
 {--path= : 输出目录，默认 storage/databak}';

    protected $description = '原子备份 MySQL 数据库，剔除日志与队列等运行时表';

    private const DEDUPE_LOCK_CONTENTION = 'backup_lock_contention';

    private const DEDUPE_CLIENT_MISSING = 'backup_client_missing';

    private const DEDUPE_DUMP_ERROR = 'backup_dump_error';

    private const DEDUPE_COS_ERROR = 'backup_cos_upload_error';

    private const DEDUPE_COS_CLEANUP_ERROR = 'backup_cos_local_cleanup_error';

    public function __construct(
        private readonly DatabaseStructureService $structureService,
        private readonly BackupService $backupService,
        private readonly BackupMetadataFactory $metadataFactory,
        private readonly MysqlToolchainChecker $toolchainChecker,
        private readonly DatabaseOperationMutex $mutex,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $connection = (string) config('database.default');
        $config = (array) config("database.connections.$connection", []);
        $driver = (string) ($config['driver'] ?? '');
        if ($driver !== 'mysql') {
            $this->error("不支持的数据库驱动: {$driver}（仅支持 Oracle MySQL）");

            return CommandAlias::FAILURE;
        }

        if (! $this->mutex->acquire()) {
            app(SystemAlert::class)->send(
                'backup',
                '定时备份跳过（互斥）',
                '已有备份/恢复任务执行中，本次备份未执行',
                [],
                self::DEDUPE_LOCK_CONTENTION,
                24,
            );
            $this->error('已有备份/恢复任务在执行，请稍后再试');

            return CommandAlias::FAILURE;
        }

        try {
            return $this->runBackup($connection, $config, $driver);
        } finally {
            $this->mutex->release();
        }
    }

    private function runBackup(string $connection, array $config, string $driver): int
    {
        try {
            $settings = app(BackupSettings::class)->read();
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return CommandAlias::FAILURE;
        }
        $keepOption = $this->option('keep');
        if ($keepOption !== null) {
            $keepDays = BackupSettings::parseRetention($keepOption);
            if ($keepDays === null) {
                $this->error('--keep 须为 0 到 36500 之间的整数');

                return CommandAlias::FAILURE;
            }
            $settings['keep_days'] = $keepDays;
        }

        try {
            $toolchain = $this->toolchainChecker->inspect(requireMysql: false, requireMysqldump: true);
            if (! $toolchain['supported'] || $toolchain['mysqldump'] === null) {
                throw new RuntimeException(implode('；', $toolchain['errors']));
            }
            $handler = $this->backupService->makeHandler($driver);
        } catch (Throwable $e) {
            $this->error($e->getMessage());
            app(SystemAlert::class)->send(
                'backup',
                '备份客户端缺失',
                $e->getMessage(),
                [],
                self::DEDUPE_CLIENT_MISSING,
                24,
            );

            return CommandAlias::FAILURE;
        }

        $path = (string) ($this->option('path') ?: storage_path('databak'));
        if (! is_dir($path) && ! mkdir($path, 0755, true) && ! is_dir($path)) {
            $this->error("创建目录失败: $path");

            return CommandAlias::FAILURE;
        }

        $abandoned = $this->backupService->purgeAbandonedFiles($path);
        if ($abandoned > 0) {
            $this->info("清理 $abandoned 项遗留 Schema 或 COS 恢复暂存目录");
        }

        $timestamp = now()->format('Ymd_His');
        $database = (string) ($config['database'] ?? '');
        $finalPath = "$path/backup_$timestamp.sql.gz";
        $partPath = "$path/backup_$timestamp.".bin2hex(random_bytes(8)).'.sql.gz.part';
        $schemaPath = "$path/backup_$timestamp.schema.json";
        $schemaPartPath = $schemaPath.'.'.bin2hex(random_bytes(8)).'.part';
        $sqlPublished = false;
        if (file_exists($finalPath) || file_exists($schemaPath)) {
            $this->error('同名备份已存在，拒绝覆盖已完成产物');

            return CommandAlias::FAILURE;
        }

        $retainedTables = $this->backupService->resolveRetainedTables($database);
        $runtimeResetTables = $this->backupService->resolveRuntimeResetTables();
        $ignoreTables = array_values(array_unique(array_merge($retainedTables, $runtimeResetTables)));
        $this->info('忽略表: '.($ignoreTables === [] ? '无' : implode(', ', $ignoreTables)));

        try {
            $this->info('导出前数据库结构...');
            $structureBefore = $this->filteredStructure($connection, $retainedTables);

            $this->info('导出并压缩中...');
            $result = $handler->backup($config, $partPath, $ignoreTables, $toolchain);
            $this->syncFile($partPath);

            $this->info('导出后数据库结构...');
            $structureAfter = $this->filteredStructure($connection, $retainedTables);
            $diff = $this->structureService->compareBackupStructures($structureBefore, $structureAfter);
            if ($this->hasStructureDifferences($diff)) {
                throw new RuntimeException('备份期间数据库结构发生变化，已拒绝发布本次备份');
            }

            $schema = $this->buildSchema(
                $structureAfter,
                $toolchain,
                $result,
                $ignoreTables,
            );
            $this->writeSchemaPart($schemaPartPath, $schema);

            $this->info('原子发布备份...');
            if (! @rename($schemaPartPath, $schemaPath)) {
                throw new RuntimeException("无法原子发布 schema.json: $schemaPath");
            }
            $this->syncDirectory($path);
            if (! @rename($partPath, $finalPath)) {
                throw new RuntimeException("无法原子发布 SQL 备份: $finalPath");
            }
            $sqlPublished = true;
            $this->syncDirectory($path);
        } catch (Throwable $e) {
            if ($sqlPublished) {
                @unlink($finalPath);
            }
            @unlink($partPath);
            @unlink($schemaPartPath);
            if ($sqlPublished) {
                try {
                    $this->syncDirectory($path);
                } catch (Throwable) {
                    // 已失败路径仅尽力持久化撤下结果，保留原始异常。
                }
            }
            $this->error('备份失败: '.$e->getMessage());
            app(SystemAlert::class)->send(
                'backup',
                '数据库备份失败',
                $e->getMessage(),
                [],
                self::DEDUPE_DUMP_ERROR,
                24,
            );

            return CommandAlias::FAILURE;
        }

        $this->info('本地备份已生成: '.$finalPath.' ('.$this->formatSize($result->outputBytes).')');
        $alert = app(SystemAlert::class);
        $alert->clearDedupe(self::DEDUPE_LOCK_CONTENTION);
        $alert->clearDedupe(self::DEDUPE_CLIENT_MISSING);
        $alert->clearDedupe(self::DEDUPE_DUMP_ERROR);

        if ($settings['cos_enabled'] && ! $this->uploadToCos($settings, $schemaPath, $finalPath)) {
            return self::COS_UPLOAD_FAILED;
        }

        try {
            if ($settings['cos_enabled'] && ! $settings['cos_keep_local']) {
                $this->removeLocalBackup($path, $finalPath, $schemaPath);
                $this->info('已清理本次通过 COS 校验的本地备份');
            }
            $this->rotateBackups($path, $settings);
        } catch (Throwable $e) {
            Log::warning('数据库备份滚动清理失败', [
                'exception' => $e::class,
                'http_status' => $e instanceof AwsException ? $e->getStatusCode() : null,
            ]);
            $message = $settings['cos_enabled']
                ? '腾讯云 COS 上传已完成，备份滚动清理未完成'
                : '本地备份已生成，滚动清理未完成';
            $this->error($message);
            $alert->send('backup', $message, $message.'，请检查存储权限、COS 列表权限或服务端日志', [], self::DEDUPE_COS_CLEANUP_ERROR, 72);

            return self::LOCAL_CLEANUP_FAILED;
        }

        $alert->clearDedupe(self::DEDUPE_COS_CLEANUP_ERROR);

        return CommandAlias::SUCCESS;
    }

    private function removeLocalBackup(string $directory, string $sqlPath, string $schemaPath): void
    {
        foreach ([$sqlPath, $schemaPath] as $path) {
            if (! @unlink($path)) {
                clearstatcache(true, $path);
                if (file_exists($path) || is_link($path)) {
                    throw new RuntimeException("无法删除本地文件: $path");
                }
            }
        }
        $this->syncDirectory($directory);
    }

    private function uploadToCos(#[\SensitiveParameter] array $settings, string $schemaPath, string $sqlPath): bool
    {
        $alert = app(SystemAlert::class);
        try {
            app(CosBackupUploader::class)->upload($settings, $schemaPath, $sqlPath);
        } catch (Throwable $e) {
            Log::warning('数据库备份上传腾讯云 COS 失败', [
                'backup' => basename($sqlPath),
                'exception' => $e::class,
                'http_status' => $e instanceof AwsException ? $e->getStatusCode() : null,
            ]);
            $message = '本地备份已保存，腾讯云 COS 上传或校验未通过，请检查 cos:HeadObject 权限和服务端日志';
            $this->error($message);
            $alert->send('backup', '数据库备份上传腾讯云 COS 失败', $message, [], self::DEDUPE_COS_ERROR, 24);

            return false;
        }

        $this->info('腾讯云 COS 备份上传与完整性校验完成');
        $alert->clearDedupe(self::DEDUPE_COS_ERROR);

        return true;
    }

    private function filteredStructure(string $connection, array $ignoreTables): array
    {
        return $this->backupService->filterStructureTables(
            $this->structureService->exportBackupStructure($connection),
            $ignoreTables,
        );
    }

    private function buildSchema(
        array $structure,
        array $toolchain,
        PipelineResult $result,
        array $ignoreTables,
    ): array {
        $structure['generated_at'] = now()->toDateTimeString();
        $includedTables = array_values(array_diff(
            array_keys($structure['tables'] ?? []),
            $ignoreTables,
        ));
        $metadata = $this->metadataFactory->make(
            structure: $structure,
            toolchain: [
                'server_version' => $toolchain['server']['version'],
                'client_version' => $toolchain['mysqldump']['version'],
            ],
            streamStats: [
                'compressed_bytes' => $result->outputBytes,
                'uncompressed_bytes' => $result->inputBytes,
                'sha256' => $result->outputSha256,
            ],
            includedTables: $includedTables,
            excludedTables: $ignoreTables,
        );

        return array_merge($structure, $metadata);
    }

    private function writeSchemaPart(string $path, array $schema): void
    {
        $json = json_encode($schema, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $stream = @fopen($path, 'xb');
        if ($stream === false) {
            throw new RuntimeException("无法创建 schema.json 临时文件: $path");
        }

        try {
            $written = fwrite($stream, $json);
            if ($written === false || $written !== strlen($json) || ! fflush($stream)) {
                throw new RuntimeException("无法写入 schema.json 临时文件: $path");
            }
            if (function_exists('fsync') && ! fsync($stream)) {
                throw new RuntimeException("无法同步 schema.json 临时文件: $path");
            }
        } finally {
            fclose($stream);
        }
    }

    private function syncFile(string $path): void
    {
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            throw new RuntimeException("无法读取备份临时文件: $path");
        }

        try {
            if (function_exists('fsync') && ! fsync($stream)) {
                throw new RuntimeException("无法同步备份临时文件: $path");
            }
        } finally {
            fclose($stream);
        }
    }

    private function syncDirectory(string $directory): void
    {
        if (! function_exists('fsync')) {
            throw new RuntimeException('当前 PHP 不支持目录 fsync');
        }
        $stream = @fopen($directory, 'rb');
        if ($stream === false) {
            throw new RuntimeException("无法打开备份目录进行同步: $directory");
        }
        $synced = @fsync($stream);
        $closed = @fclose($stream);
        if (! $synced || ! $closed) {
            throw new RuntimeException("无法同步备份目录: $directory");
        }
    }

    private function hasStructureDifferences(array $diff): bool
    {
        foreach ($diff as $changes) {
            if ($changes !== []) {
                return true;
            }
        }

        return false;
    }

    private function rotateBackups(string $directory, #[\SensitiveParameter] array $settings): void
    {
        $cos = $settings['cos_enabled'] ? app(CosBackupUploader::class) : null;
        $keepDays = $settings['keep_days'];
        $cutoff = time() - $keepDays * 86400;
        $files = $copies = [];
        foreach (glob("$directory/backup_*.sql.gz") ?: [] as $file) {
            if (str_starts_with(basename($file), 'backup_cos_')) {
                $copies[] = $file;
            } else {
                $files[] = $file;
            }
        }
        usort($files, fn (string $a, string $b): int => filemtime($b) <=> filemtime($a) ?: strcmp($b, $a));
        $expired = $keepDays > 0
            ? array_filter([...array_slice($files, $settings['min_keep']), ...$copies], fn (string $file): bool => filemtime($file) < $cutoff)
            : [];

        $cloud = $orphans = [];
        $rotateCloud = $settings['cos_keep_days'] > 0;
        if ($cos !== null && $rotateCloud) {
            [$cloud, $orphans] = $cos->scanBackups($settings);
        } elseif ($cos !== null && $expired !== []) {
            try {
                $cloud = $cos->listBackups($settings);
            } catch (AwsException $e) {
                if ($e->getStatusCode() !== 403) {
                    throw $e;
                }
                Log::warning('缺少 COS 列表权限，保留无法校验的本地过期备份');
            }
        }
        $byFilename = [];
        foreach ($cloud as $item) {
            $byFilename[$item['filename']][] = $item;
        }
        $completeCloud = array_values(array_filter(
            $cloud,
            fn (array $item): bool => ($item['prefix'] ?? null) === 'backup' && ! empty($item['has_schema']),
        ));
        $cloudCutoff = time() - $settings['cos_keep_days'] * 86400;
        $requiredNewerCloud = max(1, $settings['cos_min_keep']);

        $removed = $preserved = 0;
        foreach ($expired as $file) {
            $schema = substr($file, 0, -strlen('.sql.gz')).'.schema.json';
            if ($cos !== null
                && ! $cos->hasMatchingCopy($settings, $byFilename, $file, $schema)
                && ! ($rotateCloud && $this->expiredInCloud($cos, $byFilename, $file, $cloudCutoff))
                && ! $this->supersededInCloud($cos, $byFilename, $completeCloud, $file, $requiredNewerCloud)) {
                $preserved++;

                continue;
            }
            $this->removeLocalBackup($directory, $file, $schema);
            $removed++;
        }
        if ($removed > 0 || $preserved > 0) {
            $this->info("本地滚动清理: 删除 $removed 份，未找到通过校验的 COS 副本而保留 $preserved 份");
            if ($preserved > 0) {
                Log::info('本地数据库备份滚动清理保留部分超期备份（缺少通过校验的 COS 副本且云端更新完整备份不足）', [
                    'removed' => $removed,
                    'preserved' => $preserved,
                    'keep_days' => $keepDays,
                    'cos_min_keep' => $settings['cos_min_keep'],
                ]);
            }
        }

        if ($cos !== null && $rotateCloud) {
            try {
                foreach (array_slice($completeCloud, $settings['cos_min_keep']) as $item) {
                    $uploadedAt = strtotime($item['created_at']);
                    if ($uploadedAt === false || $uploadedAt >= $cloudCutoff) {
                        continue;
                    }
                    if (! $cos->deleteBackup($item['id'], $item['path'])) {
                        throw new RuntimeException('COS 已删除 SQL，Schema 删除未确认');
                    }
                }
                if ($orphans !== []) {
                    $cos->cleanOrphans($settings, $orphans, $cloudCutoff);
                }
            } finally {
                $cos->cleanMultipartUploads($settings);
            }
        }
    }

    /**
     * 云端没有同名对象、且备份时间早于云端保留期时，云端策略本就不再保留它，
     * 不再要求核验云端副本，避免云端轮转或手动删除后本地过期文件永久残留。
     */
    private function expiredInCloud(CosBackupUploader $cos, array $byFilename, string $sqlPath, int $cloudCutoff): bool
    {
        foreach ($cos->cloudFilenames($sqlPath) as $name) {
            if (isset($byFilename[$name])) {
                return false;
            }
        }
        $createdAt = $this->backupTimestamp($sqlPath);

        return $createdAt !== null && $createdAt < $cloudCutoff;
    }

    /**
     * 云端没有同名对象、但已存在至少 requiredNewer 份更新的完整云端备份时，
     * 允许清理超过本地保留期的历史无云端副本文件，避免长期占满本地磁盘。
     */
    private function supersededInCloud(
        CosBackupUploader $cos,
        array $byFilename,
        array $completeCloud,
        string $sqlPath,
        int $requiredNewer,
    ): bool {
        foreach ($cos->cloudFilenames($sqlPath) as $name) {
            if (isset($byFilename[$name])) {
                return false;
            }
        }
        $localTimestamp = $this->backupTimestamp($sqlPath);
        if ($localTimestamp === null) {
            return false;
        }

        $newerCount = 0;
        foreach ($completeCloud as $item) {
            $cloudTimestamp = $this->backupTimestamp((string) ($item['filename'] ?? ''));
            if ($cloudTimestamp !== null && $cloudTimestamp > $localTimestamp) {
                $newerCount++;
                if ($newerCount >= $requiredNewer) {
                    return true;
                }
            }
        }

        return false;
    }

    private function backupTimestamp(string $path): ?int
    {
        if (! preg_match('/_(\d{8}_\d{6})\.sql\.gz\z/', basename($path), $match)) {
            return null;
        }
        $createdAt = Carbon::createFromFormat('Ymd_His', $match[1]);

        return $createdAt?->getTimestamp();
    }

    private function formatSize(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $unit = 0;
        $size = (float) $bytes;
        while ($size >= 1024 && $unit < count($units) - 1) {
            $size /= 1024;
            $unit++;
        }

        return round($size, 2).' '.$units[$unit];
    }
}
