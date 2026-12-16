<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Jobs\Concerns\HasUpgradeFreezeMiddleware;
use App\Services\Order\Document\ReviewPull;
use App\Services\Order\Document\ReviewState;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

class PullCertumReviewEvents implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use HasUpgradeFreezeMiddleware, Queueable;

    public int $timeout = 95;

    public int $pagesLeft = 3;

    public ?int $sourceRevision = null;

    public function __construct(public int $orderId, public int $upstreamOrderId, public ?string $confirmedSource = null, int $pagesLeft = 3, ?int $sourceRevision = null)
    {
        $this->pagesLeft = $pagesLeft;
        $this->sourceRevision = $sourceRevision;
    }

    public int $uniqueFor = 3600;

    public static function probe(int $orderId, int $upstream, string $source): void
    {
        if (! Cache::store('runtime')->add('certum-review-probe:'.$source.':'.$upstream, true, 30)) {
            return;
        }
        $connection = config('queue.default') === 'sync' ? 'database' : config('queue.default');
        self::dispatch($orderId, $upstream, $source, sourceRevision: ReviewState::sourceRevision())
            ->onConnection($connection)->onQueue(config('queue.names.tasks'))->afterCommit();
    }

    public function uniqueId(): string
    {
        return $this->orderId.':'.$this->upstreamOrderId;
    }

    public function uniqueVia(): Repository
    {
        return Cache::store('runtime');
    }

    public function handle(ReviewPull $pull): void
    {
        if ($this->sourceRevision !== null && $this->sourceRevision !== ReviewState::sourceRevision()) {
            return;
        }
        $result = $pull->page($this->orderId, $this->upstreamOrderId, confirmedSource: $this->confirmedSource, confirmedRevision: $this->sourceRevision);
        if ($result === 'more' && $this->pagesLeft > 1) {
            self::dispatch($this->orderId, $this->upstreamOrderId, $this->confirmedSource, $this->pagesLeft - 1, $this->sourceRevision)
                ->onConnection($this->connection)->onQueue(config('queue.names.tasks'))->afterCommit();
        }
    }
}
