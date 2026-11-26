<?php

declare(strict_types=1);

namespace App\Services\Order\Document;

use App\Models\Order;
use App\Models\Scopes\UserScope;
use Illuminate\Database\Eloquent\Builder;

final class ReviewSource
{
    public static function identity(): ?string
    {
        $url = rtrim((string) get_system_setting('ca', 'url'), '/');
        $token = (string) get_system_setting('ca', 'token');

        return $url !== '' && $token !== '' ? hash('sha256', json_encode([$url, $token], JSON_THROW_ON_ERROR)) : null;
    }

    public static function supports(Order $order): bool
    {
        return strtolower($order->product?->ca ?? '') === 'certum'
            && $order->product->source === 'default';
    }

    public static function orders(int $upstreamOrderId): Builder
    {
        return Order::withoutGlobalScope(UserScope::class)
            ->whereHas('product', fn ($query) => $query->where('ca', 'certum')->where('source', 'default'))
            ->whereHas('certs', fn ($query) => $query->where('api_id', (string) $upstreamOrderId));
    }
}
