<?php

namespace App\Http\Controllers\Admin;

use App\Jobs\CreateBackupJob;
use App\Jobs\PrepareCosRestoreJob;
use App\Jobs\RestoreBackupJob;
use App\Services\Backup\BackupService;
use App\Services\Backup\BackupSettings;
use App\Services\Backup\CosBackupUploader;
use App\Services\Backup\DatabaseOperationMutex;
use App\Services\Backup\MysqlToolchainChecker;
use App\Services\Backup\Restore\RestorePreflight;
use App\Services\Backup\Restore\RestoreRequest;
use Aws\Exception\AwsException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * 数据库备份管理（admin 端）。
 * 路由：routes/api.admin.php 内 /database 前缀。
 * 下载端点走无认证路由（由 token 校验），其余端点走 api.admin 中间件。
 */
class DatabaseBackupController extends BaseController
{
    public function __construct(
        private BackupService $service,
    ) {
        parent::__construct();
    }

    /**
     * 列表：GET /api/admin/database/backups
     */
    public function index(): void
    {
        $items = $this->service->listBackups();
        $this->success([
            'items' => $items,
            'total' => count($items),
        ]);
    }

    public function cosBackups(BackupSettings $settings, CosBackupUploader $uploader): void
    {
        try {
            $connection = $settings->cosListSettings();
            $items = $connection === null ? [] : $uploader->listBackups($connection);
        } catch (ValidationException) {
            $this->error('无法列出 COS 备份，请检查备份设置');
        } catch (AwsException $e) {
            $this->error($e->getStatusCode() === 403
                ? '无法列出 COS 备份，请检查密钥及 cos:GetBucket 权限'
                : '无法列出 COS 备份，请检查存储桶配置和服务器网络');
        } catch (Throwable) {
            $this->error('无法列出 COS 备份，请检查存储桶配置和服务器网络');
        }

        $this->success(['items' => $items, 'total' => count($items)]);
    }

    public function prepareCosRestore(Request $request, string $backupId, CosBackupUploader $uploader): void
    {
        $key = $this->cosObjectKey($request);
        $this->validateCosTarget($uploader, $backupId, $key);

        $token = $this->queueCosPreparation($backupId, $key);
        $this->success(['token' => $token]);
    }

    public function downloadCosToken(Request $request, string $backupId, CosBackupUploader $uploader): void
    {
        $key = $this->cosObjectKey($request);
        $this->validateCosTarget($uploader, $backupId, $key);
        try {
            $localId = $uploader->findLocalDownload($backupId, $key, $this->service);
        } catch (AwsException) {
            // 单独授权了 GetObject 时，仍可通过后台任务取得副本。
            $localId = null;
        } catch (Throwable) {
            $this->error('无法校验 COS 对应的本地副本，请检查备份设置后重试');
        }
        if ($localId !== null) {
            $this->respondDownloadToken($localId);
        }

        $this->success(['preparation_token' => $this->queueCosPreparation($backupId, $key, forDownload: true)]);
    }

    /** 签发 token 或入队前同步校验备份 ID 与对象路径，只读配置，不访问 COS。 */
    private function validateCosTarget(CosBackupUploader $uploader, string $backupId, string $key): void
    {
        try {
            $uploader->validateTarget($backupId, $key);
        } catch (ValidationException) {
            $this->error('请检查备份设置');
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());
        }
    }

    private function queueCosPreparation(string $backupId, string $key, bool $forDownload = false): string
    {
        if (config('queue.default') === 'sync') {
            $this->error('COS 副本准备需要异步队列');
        }
        $token = $this->service->newJobToken();
        $this->service->setJobProgress($token, [
            'status' => 'queued',
            'updated_at' => now()->toDateTimeString(),
        ]);
        PrepareCosRestoreJob::dispatch($token, $backupId, $key, $forDownload)->onQueue(config('queue.names.tasks'));

        return $token;
    }

    public function destroyCos(Request $request, string $backupId, CosBackupUploader $uploader, DatabaseOperationMutex $mutex): void
    {
        $key = $this->cosObjectKey($request);
        if (! $mutex->acquire()) {
            $this->error('已有备份或恢复任务在执行，请稍后再试');
        }
        try {
            $complete = $uploader->deleteBackup($backupId, $key);
        } catch (AwsException) {
            $this->error('COS 删除未获确认，请检查 cos:DeleteObject 权限后重试');
        } catch (Throwable) {
            $this->error('无法删除 COS 备份，请检查存储桶配置或刷新列表后重试');
        } finally {
            $mutex->release();
        }
        if (! $complete) {
            $this->error('COS 已删除 SQL 备份，Schema 删除未获确认，请重试');
        }

        $this->success();
    }

    public function settings(BackupSettings $settings): void
    {
        try {
            $data = $settings->forDisplay();
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());
        }

        $this->success($data);
    }

    public function updateSettings(Request $request, BackupSettings $settings): void
    {
        try {
            $settings->update($request->json()->all());
        } catch (ValidationException $e) {
            $this->error($e->getMessage(), $e->errors());
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());
        }

        $this->success();
    }

    public function testBackupConnection(Request $request, BackupSettings $settings, CosBackupUploader $uploader): void
    {
        try {
            $connection = $settings->connectionSettings($request->json()->all());
        } catch (ValidationException $e) {
            $this->error($e->getMessage(), $e->errors());
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());
        }

        try {
            $uploader->testConnection($connection);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());
        }

        $this->success();
    }

    /**
     * 触发异步创建：POST /api/admin/database/backups
     * 返回 token，由前端轮询 /jobs/{token} 拿进度。
     */
    public function store(): void
    {
        $inspection = app(MysqlToolchainChecker::class)->inspect(requireMysql: false, requireMysqldump: true);
        if (! $inspection['supported']) {
            $this->error('MySQL 工具链不受支持', $inspection['errors']);
        }

        $token = $this->service->newJobToken();
        $adminId = (int) ($this->guard->id() ?? 0);

        $this->service->setJobProgress($token, [
            'status' => 'queued',
            'message' => '任务已入队',
            'admin_id' => $adminId,
            'updated_at' => now()->toDateTimeString(),
        ]);

        CreateBackupJob::dispatch($token, $adminId)
            ->onQueue(config('queue.names.tasks'));

        $this->success(['token' => $token]);
    }

    public function restorePreflight(string $backupId): void
    {
        $adminId = (int) ($this->guard->id() ?? 0);
        $report = app(RestorePreflight::class)->inspect(
            new RestoreRequest($backupId, false, 'admin:'.$adminId),
        );

        $this->success($this->publicPreflightReport($report));
    }

    /**
     * 触发异步恢复：POST /api/admin/database/backups/{backupId}/restore
     * body: { allow_schema_difference: boolean }
     */
    public function restore(Request $request, string $backupId): void
    {
        $validator = Validator::make($request->all(), [
            'allow_schema_difference' => ['required', 'boolean'],
            'mode' => ['prohibited'],
        ]);
        if ($validator->fails()) {
            $this->unprocessable('提交数据验证失败', ['errors' => $validator->errors()->toArray()]);
        }
        $allowSchemaDifference = (bool) $validator->validated()['allow_schema_difference'];

        $backup = $this->service->resolveBackup($backupId);
        if ($backup === null) {
            $this->error('备份不存在');
        }

        $adminId = (int) ($this->guard->id() ?? 0);
        $report = app(RestorePreflight::class)->inspect(
            new RestoreRequest($backupId, $allowSchemaDifference, 'admin:'.$adminId),
        );
        if (($report['runnable'] ?? false) !== true) {
            $message = ($report['hard_blockers'] ?? []) !== []
                ? '恢复预检存在硬阻断'
                : '恢复预检需要确认 Schema 差异';
            $this->unprocessable($message, ['data' => $this->publicPreflightReport($report)]);
        }
        $token = $this->service->newJobToken();

        $this->service->setJobProgress($token, [
            'status' => 'queued',
            'message' => '任务已入队',
            'backup_id' => $backupId,
            'admin_id' => $adminId,
            'updated_at' => now()->toDateTimeString(),
        ]);

        RestoreBackupJob::dispatch($token, $backupId, $allowSchemaDifference, 'admin:'.$adminId)
            ->onQueue(config('queue.names.tasks'));

        $this->success(['token' => $token]);
    }

    /**
     * 删除：DELETE /api/admin/database/backups/{backupId}
     */
    public function destroy(string $backupId, BackupSettings $settings, CosBackupUploader $uploader, DatabaseOperationMutex $mutex): void
    {
        if (! $mutex->acquire()) {
            $this->error('已有备份或恢复任务在执行，请稍后再试');
        }
        try {
            $backup = $this->service->resolveBackup($backupId);
            if ($backup === null) {
                $this->error('备份不存在');
            }
            $connection = $settings->read();
            if ($connection['cos_enabled']) {
                try {
                    $connection = $settings->validateCos($connection);
                    $cloud = collect($uploader->listBackups($connection))->groupBy('filename')->all();
                    $verified = $uploader->hasMatchingCopy($connection, $cloud, $backup['sql'], $backup['schema']);
                } catch (Throwable) {
                    $verified = false;
                }
                if (! $verified) {
                    $this->error('未能校验对应的 COS 备份，已保留本地文件');
                }
            }
            $count = $this->service->deleteBackup($backupId);
        } finally {
            $mutex->release();
        }
        $this->success(['deleted' => $count]);
    }

    /**
     * 签发一次性下载 token：POST /api/admin/database/backups/{backupId}/download-token
     */
    public function downloadToken(string $backupId): void
    {
        $backup = $this->service->resolveBackup($backupId);
        if ($backup === null) {
            $this->error('备份不存在');
        }

        $this->respondDownloadToken($backupId);
    }

    private function respondDownloadToken(string $backupId): never
    {
        $adminId = (int) ($this->guard->id() ?? 0);
        $token = $this->service->issueDownloadToken($backupId, $adminId);

        $this->success([
            'token' => $token,
            'expires_in' => BackupService::DOWNLOAD_TOKEN_TTL,
            'url' => url('/api/admin/database/backups/download').'?token='.$token,
        ]);
    }

    /**
     * 一次性下载：GET /api/admin/database/backups/download?token=...
     * 无 admin 中间件，由 token 校验。
     */
    public function download(Request $request): BinaryFileResponse|Response
    {
        $token = (string) $request->query('token', '');
        if ($token === '' || ! preg_match('/^[A-Za-z0-9]{40}$/', $token)) {
            abort(404);
        }

        $backupId = $this->service->consumeDownloadToken($token);
        if ($backupId === null) {
            abort(404);
        }

        $backup = $this->service->resolveBackup($backupId);
        if ($backup === null) {
            abort(404);
        }

        return response()->download(
            $backup['sql'],
            basename($backup['sql']),
            [
                'Content-Type' => 'application/gzip',
                'Cache-Control' => 'no-store',
            ]
        );
    }

    /** @return array<string, mixed> */
    private function publicPreflightReport(array $report): array
    {
        return array_intersect_key($report, array_flip([
            'runnable',
            'hard_blockers',
            'confirmations',
            'warnings',
            'artifact',
            'toolchain',
            'versions',
            'schema',
            'space',
            'state',
        ]));
    }

    private function cosObjectKey(Request $request): string
    {
        $key = $request->json('path');
        if (! is_string($key) || $key === '' || strlen($key) > 1024) {
            $this->error('COS 备份对象无效，请刷新列表');
        }

        return $key;
    }

    /** @param array<string, mixed> $payload */
    private function unprocessable(string $message, array $payload): never
    {
        throw new HttpResponseException(response()->json([
            'code' => 0,
            'msg' => $message,
        ] + $payload, 422, [], JSON_UNESCAPED_UNICODE));
    }
}
