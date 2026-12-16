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
        $instance = DB::table('certum_review_state')->useWritePdo()->where('id', 1)->value('instance_id');

        return $instance ?? DB::transaction(fn () => self::lockedValue(
            'certum_review_state', ['id' => 1], 'instance_id', ['instance_id' => (string) Str::uuid()],
        ), 3);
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

    /** 在调用方事务内直接取得排他锁，已有行保留原值。 */
    public static function lockedValue(string $table, array $key, string $column, array $defaults = []): mixed
    {
        DB::table($table)->upsert($key + $defaults, array_keys($key), [array_key_first($key)]);

        return DB::table($table)->where($key)->lockForUpdate()->value($column);
    }
}
