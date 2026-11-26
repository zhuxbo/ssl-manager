<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Jobs\Concerns\HasUpgradeFreezeMiddleware;
use App\Services\Order\Document\ReviewPull;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class PullCertumReviewEvents implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use HasUpgradeFreezeMiddleware, Queueable;

    public function __construct(public int $orderId, public int $upstreamOrderId, public ?string $confirmedSource = null) {}

    public int $uniqueFor = 300;

    public function uniqueId(): string
    {
        return $this->orderId.':'.$this->upstreamOrderId;
    }

    public function handle(ReviewPull $pull): void
    {
        if ($pull->page($this->orderId, $this->upstreamOrderId, confirmedSource: $this->confirmedSource) === 'more') {
            self::dispatch($this->orderId, $this->upstreamOrderId, $this->confirmedSource)
                ->onQueue(config('queue.names.tasks'))->afterCommit();
        }
    }
}
