<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Jobs\Concerns\HasUpgradeFreezeMiddleware;
use App\Services\Backup\BackupService;
use App\Services\Backup\CosRestorePreparation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class PrepareCosRestoreJob implements ShouldQueue
{
    use Dispatchable, HasUpgradeFreezeMiddleware, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public int $maxExceptions = 1;

    public bool $failOnTimeout = true;

    public int $timeout;

    public bool $forDownload = false;

    public function __construct(
        public string $token,
        public string $objectId,
        public string $objectKey,
        bool $forDownload = false,
    ) {
        $this->forDownload = $forDownload;
        $connection = config('queue.default');
        $retryAfter = (int) config("queue.connections.$connection.retry_after", 900);
        $this->timeout = max(1, min(840, $retryAfter - 10));
    }

    public function handle(CosRestorePreparation $preparation): void
    {
        $this->progress('running', 'cos_download');
        try {
            $backupId = $preparation->prepare(
                $this->objectId,
                $this->objectKey,
                fn () => $this->progress('running', 'cos_verify'),
                $this->forDownload,
            );
            $this->progress('completed', 'cos_verify', $backupId);
        } catch (Throwable $e) {
            $this->failed($e);
        }
    }

    public function failed(?Throwable $e): void
    {
        Log::warning('COS 恢复副本准备失败', ['exception' => $e === null ? null : $e::class]);
        $this->progress('failed', 'cos_prepare_failed');
    }

    private function progress(string $status, string $stage, ?string $backupId = null): void
    {
        app(BackupService::class)->setJobProgress($this->token, [
            'status' => $status,
            'stage' => $stage,
            'backup_id' => $backupId,
            'updated_at' => now()->toDateTimeString(),
        ]);
    }
}
