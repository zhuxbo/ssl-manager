<?php

declare(strict_types=1);

namespace App\Services\Order\Document;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ReviewState
{
    public const CAPABILITY = ['version' => 1, 'path' => '/api/v2/review-events'];

    public static function instanceId(): string
    {
        $query = DB::table('certum_review_state')->where('id', 1);
        $instance = (clone $query)->value('instance_id');
        if ($instance === null) {
            DB::table('certum_review_state')->insertOrIgnore(['id' => 1, 'instance_id' => (string) Str::uuid()]);
            $instance = $query->useWritePdo()->value('instance_id');
        }

        return $instance;
    }

    public static function sourceRevision(bool $lock = false): int
    {
        self::instanceId();
        $query = DB::table('certum_review_state')->useWritePdo()->where('id', 1);

        return (int) ($lock ? $query->lockForUpdate() : $query)->value('source_revision');
    }

    public static function sourceCurrent(string $source, int $revision): bool
    {
        return self::sourceRevision(lock: true) === $revision && ReviewSource::identity() === $source
            && ! DB::table('certum_review_source_aliases')->where('old_source', $source)->exists();
    }

    public static function connectedAt(string $source, string $observedAt): string
    {
        return self::lockedValue('certum_review_sources', ['source' => $source], 'connected_at', ['connected_at' => $observedAt]);
    }

    /**
     * 加排他锁读取一行的某一列，行不存在时才创建。
     *
     * 不能对已有的行先 insertOrIgnore 再加锁：重复键会让并发事务各自持有共享锁，
     * 随后都要升级为排他锁而互相等待，MySQL 判为死锁。
     */
    public static function lockedValue(string $table, array $key, string $column, array $defaults = []): mixed
    {
        $query = DB::table($table)->where($key);
        $row = (clone $query)->lockForUpdate()->first([$column]);
        if ($row === null) {
            DB::table($table)->insertOrIgnore($key + $defaults);
            $row = $query->lockForUpdate()->first([$column]);
        }

        return $row->{$column};
    }
}
