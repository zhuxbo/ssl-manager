<?php

declare(strict_types=1);

namespace App\Services\Order\Document;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use stdClass;

final class ReviewCapability
{
    public static function status(string $source, int $upstream): ?stdClass
    {
        return DB::table('certum_review_capabilities')->useWritePdo()
            ->where(self::key($source, $upstream))->first();
    }

    public static function deferred(?stdClass $status): bool
    {
        return ($status->retry_at ?? null) > now('UTC')->format('Y-m-d H:i:s.u');
    }

    public static function verified(?stdClass $status): bool
    {
        return ($status->verified_at ?? null) !== null && $status->status !== 'unsupported';
    }

    public static function confirm(string $source, int $upstream): void
    {
        DB::table('certum_review_capabilities')->updateOrInsert(self::key($source, $upstream), [
            'status' => 'supported', 'failures' => 0, 'retry_at' => null,
            'verified_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);
    }

    public static function fail(string $source, int $upstream, string $status, ?string $retryAfter): void
    {
        $previous = self::status($source, $upstream);
        $failures = $previous?->status === $status ? min(16, $previous->failures + 1) : 1;
        $seconds = match ($status) {
            'unsupported' => min(86400, 300 * 2 ** ($failures - 1)),
            'rate_limited' => $retryAfter !== null && ctype_digit($retryAfter) ? max(1, (int) $retryAfter) : 60,
            'unauthorized', 'forbidden' => min(3600, 300 * 2 ** ($failures - 1)),
            default => min(3600, 30 * 2 ** ($failures - 1)),
        };
        DB::table('certum_review_capabilities')->updateOrInsert(self::key($source, $upstream), [
            'status' => $status, 'failures' => $failures,
            ...($status === 'unsupported' || $previous?->status === 'unsupported' ? ['verified_at' => null] : []),
            'retry_at' => now('UTC')->addSeconds(min($seconds, 31536000))->format('Y-m-d H:i:s.u'),
        ]);
        if (in_array($status, ['unauthorized', 'forbidden', 'upstream_rejected'], true)) {
            Log::warning('Certum 审核上游拒绝读取', ['source' => $source, 'upstream_order_id' => $upstream, 'reason' => $status]);
        }
    }

    /** 上游已升级的证据出现后，取消这张订单「上游不支持」的等待；只清等待时间，失败次数保留。 */
    public static function resume(string $source, int $upstream): void
    {
        DB::table('certum_review_capabilities')->where(self::key($source, $upstream))->where('status', 'unsupported')
            ->update(['retry_at' => null]);
    }

    private static function key(string $source, int $upstream): array
    {
        return ['source' => $source, 'upstream_order_id' => $upstream];
    }
}
