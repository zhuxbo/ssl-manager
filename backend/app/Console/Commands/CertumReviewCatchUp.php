<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\DeliverCertumReviewEvent;
use App\Jobs\PullCertumReviewEvents;
use App\Models\Cert;
use App\Services\Order\Document\ReviewEvent;
use App\Services\Order\Document\ReviewPull;
use App\Services\Order\Document\ReviewSource;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

final class CertumReviewCatchUp extends Command
{
    protected $signature = 'certum:review-events-catch-up {--from=} {--until=} {--historical}';

    protected $description = '补拉 Certum 审核事件及核对未决投递';

    public function handle(ReviewPull $pull): int
    {
        $source = ReviewSource::identity();
        if ($source === null) {
            if ($this->option('historical') || $this->option('from') !== null || $this->option('until') !== null) {
                $this->error('历史补拉需要配置上游账户');

                return self::FAILURE;
            }
            $this->queueDeliveries();

            return self::SUCCESS;
        }
        $certs = Cert::query()->select(['id', 'order_id', 'api_id'])
            ->whereNotNull('api_id')->where('api_id', '<>', '')
            ->whereHas('order.product', fn ($query) => $query->where('ca', 'certum')->where('source', 'default'));

        if ($this->option('historical')) {
            $window = $this->window();
            if ($window === null) {
                $this->error('请指定已结束的有效历史时间窗');

                return self::FAILURE;
            }

            return $this->historical($pull, $certs, $source, $window);
        }
        if ($this->option('from') !== null || $this->option('until') !== null) {
            $this->error('时间窗参数只用于历史补拉');

            return self::FAILURE;
        }

        $recent = now()->subDays(30);
        (clone $certs)->where(function ($query) use ($source, $recent) {
            $query->whereIn('status', ['processing', 'approving', 'cancelling'])
                ->orWhere('updated_at', '>=', $recent)
                ->orWhereExists(fn ($sub) => $sub->selectRaw('1')->from('certum_review_hints')
                    ->where('source', $source)->whereNull('consumed_at')->whereColumn('upstream_order_id', 'certs.api_id'))
                ->orWhereExists(fn ($sub) => $sub->selectRaw('1')->from('certum_review_cursors')
                    ->where('source', $source)->whereNotNull('through')->whereColumn('local_order_id', 'certs.order_id')
                    ->whereColumn('upstream_order_id', 'certs.api_id'))
                ->orWhereExists(fn ($sub) => $sub->selectRaw('1')->from('certum_review_inbox')
                    ->where('source', $source)->whereColumn('upstream_order_id', 'certs.api_id')
                    ->where(fn ($sub) => $sub->where('status', 'unbound')->orWhere(fn ($current) => $current->where('status', 'waiting')
                        ->whereColumn('local_order_id', 'certs.order_id'))));
        })->chunkById(100, function ($certs) {
            foreach ($certs->unique(fn (Cert $cert) => $cert->order_id.':'.$cert->api_id) as $cert) {
                if (filter_var($cert->api_id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false) {
                    PullCertumReviewEvents::dispatch($cert->order_id, (int) $cert->api_id)->onQueue(config('queue.names.tasks'))->afterCommit();
                }
            }
        });

        $this->scheduleOlder($certs, $source, $recent);

        $this->queueDeliveries();

        return self::SUCCESS;
    }

    private function queueDeliveries(): void
    {
        DB::table('certum_review_notifications')
            ->where(function ($query) {
                $query->where('status', 'pending')->orWhere(function ($query) {
                    $query->whereIn('status', ['sending', 'unknown'])->where('checked_at', '<=', now('UTC')->subMinutes(5))
                        ->where(fn ($sub) => $sub->where('channel', 'callback')->orWhere('status', 'sending'));
                });
            })->chunkById(100, function ($deliveries) {
                foreach ($deliveries as $delivery) {
                    DeliverCertumReviewEvent::dispatch((int) $delivery->id)->onQueue(config('queue.names.notifications'))->afterCommit();
                }
            });
    }

    /** @param Builder<Cert> $certs */
    private function scheduleOlder(Builder $certs, string $source, \DateTimeInterface $recent): void
    {
        $checkpoint = ['stream' => ReviewEvent::hash(['periodic-older', $source])];
        $after = (int) DB::table('certum_review_cursors')->where($checkpoint)->value('after');
        $older = $certs->where('updated_at', '<', $recent)->whereNotIn('status', ['processing', 'approving', 'cancelling'])
            ->where('id', '>', $after)->orderBy('id')->limit(100)->get();
        foreach ($older->unique(fn (Cert $cert) => $cert->order_id.':'.$cert->api_id) as $cert) {
            if (filter_var($cert->api_id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false) {
                PullCertumReviewEvents::dispatch($cert->order_id, (int) $cert->api_id)->onQueue(config('queue.names.tasks'))->afterCommit();
            }
        }

        DB::table('certum_review_cursors')->updateOrInsert($checkpoint, [
            'source' => $source, 'upstream_order_id' => 0, 'local_order_id' => 0, 'after' => $older->count() < 100 ? 0 : $older->last()->id,
        ]);
    }

    private function window(): ?array
    {
        $from = $this->option('from');
        $until = $this->option('until');
        if (! is_string($from) || $from === '' || ! is_string($until) || $until === '') {
            return null;
        }
        try {
            $from = ReviewEvent::time($from);
            $until = ReviewEvent::time($until);
        } catch (Throwable) {
            return null;
        }

        return $from < $until && $until <= now('UTC')->format('Y-m-d H:i:s.u') ? [$from, $until] : null;
    }

    /** @param Builder<Cert> $certs */
    private function historical(ReviewPull $pull, Builder $certs, string $source, array $window): int
    {
        $checkpoint = ['stream' => ReviewEvent::hash(['historical-scan', $source, $window])];
        $cursor = DB::table('certum_review_cursors')->where($checkpoint);
        $after = (int) (clone $cursor)->value('after');

        foreach ($certs->where('id', '>', $after)->lazyById(100) as $cert) {
            if (filter_var($cert->api_id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false) {
                do {
                    $result = $pull->page($cert->order_id, (int) $cert->api_id, $window);
                } while ($result === 'more');
                if ($result === 'unavailable') {
                    $this->error('补拉未完成，已保留进度。订单 '.$cert->order_id);

                    return self::FAILURE;
                }
            }
            DB::table('certum_review_cursors')->updateOrInsert($checkpoint, [
                'source' => $source, 'upstream_order_id' => 0, 'local_order_id' => 0, 'after' => $cert->id,
            ]);
        }
        $cursor->delete();

        return self::SUCCESS;
    }
}
