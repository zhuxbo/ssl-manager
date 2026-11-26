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

    public static function connectedAt(string $source, string $observedAt): string
    {
        DB::table('certum_review_sources')->insertOrIgnore(['source' => $source, 'connected_at' => $observedAt]);

        return DB::table('certum_review_sources')->where('source', $source)->lockForUpdate()->value('connected_at');
    }
}
