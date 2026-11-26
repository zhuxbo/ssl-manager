<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Jobs\Concerns\HasUpgradeFreezeMiddleware;
use App\Services\Order\Document\ReviewDelivery;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class DeliverCertumReviewEvent implements ShouldQueue
{
    use HasUpgradeFreezeMiddleware, Queueable;

    public int $tries = 5;

    // Freeze releases can consume attempts. A claimed delivery is never posted again.
    public int $maxExceptions = 1;

    public function __construct(public int $deliveryId) {}

    public function handle(ReviewDelivery $delivery): void
    {
        $delivery->run($this->deliveryId);
    }
}
