<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Jobs\Concerns\HasUpgradeFreezeMiddleware;
use App\Services\Order\Document\ReviewDelivery;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

class DeliverCertumReviewEvent implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use HasUpgradeFreezeMiddleware, Queueable;

    public int $tries = 5;

    // Freeze releases can consume attempts. A claimed delivery is never posted again.
    public int $maxExceptions = 1;

    public int $uniqueFor = 3600;

    public function __construct(public int $deliveryId) {}

    public function uniqueId(): string
    {
        return (string) $this->deliveryId;
    }

    public function uniqueVia(): Repository
    {
        return Cache::store('runtime');
    }

    public function handle(ReviewDelivery $delivery): void
    {
        $delay = $delivery->run($this->deliveryId);
        if ($delay !== null && config('queue.default') !== 'sync') {
            self::dispatch($this->deliveryId)->onQueue(config('queue.names.notifications'))->delay($delay);
        }
    }
}
