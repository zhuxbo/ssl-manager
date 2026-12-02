<?php

namespace App\Services\Order\Document;

use Illuminate\Support\Facades\DB;

final class ReviewMailReader
{
    private static function key(int $account, ?string $endpoint): array
    {
        return ['reader' => hash('sha256', json_encode([$account, $endpoint], JSON_THROW_ON_ERROR))];
    }

    public static function remember(int $account, ?string $endpoint, bool $supports): void
    {
        $key = self::key($account, $endpoint);
        if ($supports) {
            DB::table('certum_review_mail_readers')->insertOrIgnore($key);
        } else {
            DB::table('certum_review_mail_readers')->where($key)->delete();
        }
    }

    public static function supports(int $account, ?string $endpoint): bool
    {
        return DB::table('certum_review_mail_readers')->useWritePdo()->where(self::key($account, $endpoint))->exists();
    }
}
