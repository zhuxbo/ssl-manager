<?php

declare(strict_types=1);

namespace App\Services\Order\Document;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

final class ReviewState
{
    public const CAPABILITY = ['version' => 1, 'path' => '/api/v2/review-events'];

    public static function enabled(): bool
    {
        return config('certum-review.enabled') === true;
    }

    public static function activate(): stdClass
    {
        return DB::transaction(function () {
            $state = DB::table('certum_review_state')->where('id', 1);
            if (! (clone $state)->exists()) {
                DB::table('certum_review_state')->insertOrIgnore(['id' => 1, 'instance_id' => (string) Str::uuid()]);
            }

            $current = $state->lockForUpdate()->first();
            if ($current->enabled_at === null) {
                $current->enabled_at = now('UTC')->format('Y-m-d H:i:s.u');
                $state->update(['enabled_at' => $current->enabled_at]);
            }

            return $current;
        });
    }

    public static function pause(): void
    {
        DB::table('certum_review_state')->where('id', 1)->whereNotNull('enabled_at')->update(['enabled_at' => null]);
    }
}
