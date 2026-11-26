<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Order\Document\ReviewDelivery;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class DeliverCertumReviewEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $deliveryId) {}

    public function handle(ReviewDelivery $delivery): void
    {
        $delivery->run($this->deliveryId);
    }
}
