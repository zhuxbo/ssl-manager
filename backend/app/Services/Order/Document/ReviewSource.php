<?php

declare(strict_types=1);

namespace App\Services\Order\Document;

use App\Models\Order;
use App\Models\Product;
use App\Models\Scopes\UserScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class ReviewSource
{
    public const string SLOT = 'default/ca';

    public static function identity(): ?string
    {
        $settings = get_system_setting('ca');

        return (string) ($settings['token'] ?? '') !== '' ? self::identityForUrl((string) ($settings['url'] ?? '')) : null;
    }

    public static function legacyIdentity(): ?string
    {
        $settings = get_system_setting('ca');
        $url = rtrim((string) ($settings['url'] ?? ''), '/');
        $token = (string) ($settings['token'] ?? '');

        return $url !== '' && $token !== '' ? hash('sha256', json_encode([$url, $token], JSON_THROW_ON_ERROR)) : null;
    }

    public static function identityForUrl(string $url): ?string
    {
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = $parts['host'] ?? '';
        if (! in_array($scheme, ['http', 'https'], true) || $host === ''
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts ?: []))
            || preg_match('/[\x00-\x20\x7f]/', $url) !== 0) {
            return null;
        }
        $port = $parts['port'] ?? null;
        $authority = str_starts_with($host, '[') ? $host : mb_strtolower($host, 'UTF-8');
        if ($port !== null && $port !== ($scheme === 'https' ? 443 : 80)) {
            $authority .= ':'.$port;
        }
        $normalized = $scheme.'://'.$authority.rtrim($parts['path'] ?? '', '/');

        return hash('sha256', json_encode(['manager-upstream-v2', self::SLOT, $normalized],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS));
    }

    public static function supports(Order $order): bool
    {
        return self::supportsProduct($order->product);
    }

    public static function supportsProduct(?Product $product): bool
    {
        return $product !== null && strtolower($product->ca) === 'certum' && $product->source === 'default'
            && in_array($product->validation_type, ['ov', 'ev'], true)
            && in_array($product->product_type, [Product::TYPE_SSL, Product::TYPE_CODESIGN, Product::TYPE_DOCSIGN, Product::TYPE_SMIME], true);
    }

    /** @param Builder<Product> $query */
    public static function candidates(Builder $query): void
    {
        $query->where('ca', 'certum')->where('source', 'default')->whereIn('validation_type', ['ov', 'ev'])
            ->whereIn('product_type', [Product::TYPE_SSL, Product::TYPE_CODESIGN, Product::TYPE_DOCSIGN, Product::TYPE_SMIME]);
    }

    public static function orders(int $upstreamOrderId): Builder
    {
        return Order::withoutGlobalScope(UserScope::class)
            ->whereHas('product', self::candidates(...))
            ->whereHas('certs', fn ($query) => $query->where('api_id', (string) $upstreamOrderId));
    }

    public static function bound(int $orderId): bool
    {
        return DB::table('certum_review_bindings')->useWritePdo()->where('local_order_id', $orderId)->exists();
    }

    public static function confirmed(int $orderId, mixed $apiId): bool
    {
        if (self::bound($orderId)) {
            return true;
        }
        $source = self::identity();
        $upstream = self::upstreamOrderId($apiId);

        return $source !== null && $upstream !== null && ReviewCapability::verified(ReviewCapability::status($source, $upstream));
    }

    public static function upstreamOrderId(mixed $apiId): ?int
    {
        $id = filter_var($apiId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 9007199254740991]]);

        return $id === false ? null : $id;
    }
}
