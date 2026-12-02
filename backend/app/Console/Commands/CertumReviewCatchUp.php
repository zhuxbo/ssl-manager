<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\DeliverCertumReviewEvent;
use App\Jobs\PullCertumReviewEvents;
use App\Models\Cert;
use App\Services\Order\Document\ReviewDelivery;
use App\Services\Order\Document\ReviewEvent;
use App\Services\Order\Document\ReviewPull;
use App\Services\Order\Document\ReviewSource;
use App\Services\Order\Document\ReviewState;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Throwable;

final class CertumReviewCatchUp extends Command
{
    public const int MAX_READY_QUEUE_DEPTH = 200;

    protected $signature = 'certum:review-events-catch-up {--from=} {--until=} {--historical} {--repair-order=}';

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
            ->whereHas('order.product', ReviewSource::candidates(...));

        if ($this->option('historical')) {
            $window = $this->window();
            if ($window === null) {
                $this->error('请指定已结束的有效历史时间窗');

                return self::FAILURE;
            }

            $repair = $this->option('repair-order');
            if ($repair !== null) {
                $order = ReviewSource::upstreamOrderId($repair);
                if ($order === null) {
                    return self::INVALID;
                }
                $certs->where('order_id', $order);
            }

            return $this->historical($pull, $certs, $source, $window, $repair !== null);
        }
        if ($this->option('from') !== null || $this->option('until') !== null || $this->option('repair-order') !== null) {
            $this->error('时间窗参数只用于历史补拉');

            return self::FAILURE;
        }

        if (! (clone $certs)->exists()) {
            $this->queueDeliveries();

            return self::SUCCESS;
        }
        $tasksQueue = (string) config('queue.names.tasks', 'tasks');
        $tasksDepth = $this->readyQueueDepth($tasksQueue);
        if ($tasksDepth >= self::MAX_READY_QUEUE_DEPTH) {
            Log::warning('[certum:review-events-catch-up] tasks 队列积压超限，跳过本轮审核事件周期拉取', [
                'queue' => $tasksQueue,
                'depth' => $tasksDepth,
                'limit' => self::MAX_READY_QUEUE_DEPTH,
            ]);
        } else {
            $priority = (clone $certs)->where(function ($query) use ($source) {
                $query->whereExists(fn ($sub) => $sub->selectRaw('1')->from('certum_review_hints')
                    ->where('source', $source)->whereNull('consumed_at')->whereColumn('upstream_order_id', 'certs.api_id'))
                    ->orWhereExists(fn ($sub) => $sub->selectRaw('1')->from('certum_review_cursors')
                        ->where('source', $source)->whereNotNull('checked_at')->whereNotNull('through')->whereColumn('local_order_id', 'certs.order_id')
                        ->whereColumn('upstream_order_id', 'certs.api_id'))
                    ->orWhereExists(fn ($sub) => $sub->selectRaw('1')->from('certum_review_inbox')
                        ->where('source', $source)->whereColumn('upstream_order_id', 'certs.api_id')
                        ->whereIn('status', ['unbound', 'waiting', 'mail_unbound', 'mail_waiting']));
            });
            $selected = $this->schedule($priority, $source, 'periodic-priority', 40, []);
            $this->schedule($certs, $source, 'periodic', 100, $selected);
        }

        $this->queueDeliveries();

        return self::SUCCESS;
    }

    private function queueDeliveries(): void
    {
        $notificationsQueue = (string) config('queue.names.notifications', 'notifications');
        $notificationsDepth = $this->readyQueueDepth($notificationsQueue);
        if ($notificationsDepth >= self::MAX_READY_QUEUE_DEPTH) {
            Log::warning('[certum:review-events-catch-up] notifications 队列积压超限，跳过本轮审核通知补派', [
                'queue' => $notificationsQueue,
                'depth' => $notificationsDepth,
                'limit' => self::MAX_READY_QUEUE_DEPTH,
            ]);

            return;
        }

        DB::table('certum_review_notifications')
            ->where(fn ($query) => $query->whereNull('next_check_at')->orWhere('next_check_at', '<=', now('UTC')))
            ->where(function ($query) {
                $query->whereIn('status', ['pending', 'mail_pending', 'waiting_template', 'mail_wait_template'])->orWhere(function ($query) {
                    $query->where('status', 'skipped_template_missing')->whereNull('notification_id');
                })->orWhere(function ($query) {
                    $query->whereIn('status', ['sending', 'unknown'])->where('checked_at', '<=', now('UTC')->subMinutes(2))
                        ->where('lookup_attempts', '<', ReviewDelivery::MAX_LOOKUPS)
                        ->where(fn ($sub) => $sub->where('channel', 'callback')->orWhere('status', 'sending'));
                });
            })->chunkById(100, function ($deliveries) {
                foreach ($deliveries as $delivery) {
                    DeliverCertumReviewEvent::dispatch((int) $delivery->id)->onQueue(config('queue.names.notifications'))->afterCommit();
                }
            });
    }

    private function readyQueueDepth(string $queue): int
    {
        $connection = (string) config('queue.default', 'database');
        if ($connection === 'sync') {
            $connection = 'database';
        }
        $driver = (string) config("queue.connections.{$connection}.driver", '');

        try {
            if ($driver === 'redis') {
                $redisConnection = (string) config("queue.connections.{$connection}.connection", 'default');
                $redis = Redis::connection($redisConnection);
                $ready = (int) $redis->command('llen', ["queues:{$queue}"]);
                $dueDelayed = (int) $redis->command('zcount', ["queues:{$queue}:delayed", '-inf', (string) now()->timestamp]);

                return max(0, $ready + $dueDelayed);
            }

            if ($driver === 'database') {
                $table = (string) config("queue.connections.{$connection}.table", 'jobs');

                return (int) DB::table($table)
                    ->where('queue', $queue)
                    ->whereNull('reserved_at')
                    ->where('available_at', '<=', now()->timestamp)
                    ->count();
            }
        } catch (Throwable) {
            return 0;
        }

        return 0;
    }

    /** @param Builder<Cert> $certs */
    private function schedule(Builder $certs, string $source, string $kind, int $limit, array $selected): array
    {
        $revision = ReviewState::sourceRevision();
        $checkpoint = ['stream' => ReviewEvent::hash([$kind, $source])];
        $cursor = DB::table('certum_review_cursors')->where($checkpoint);
        $after = (int) (clone $cursor)->value('after');
        // 先限定本轮检查窗口，即使整窗都在退避，也只核对这些证书的能力记录。
        $ids = $certs->where('id', '>', $after)->orderBy('id')->limit($limit)->pluck('id');
        $next = $ids->count() === $limit ? (int) $ids->last() : 0;
        $due = Cert::query()->whereKey($ids)->whereNotExists(fn ($sub) => $sub->selectRaw('1')
            ->from('certum_review_capabilities')->where('source', $source)
            ->whereColumn('upstream_order_id', 'certs.api_id')
            ->where('retry_at', '>', now('UTC')->format('Y-m-d H:i:s.u')))
            ->orderBy('id')->get(['id', 'api_id', 'order_id']);
        foreach ($due as $cert) {
            $upstream = ReviewSource::upstreamOrderId($cert->api_id);
            if ($upstream === null || isset($selected[$upstream])) {
                continue;
            }
            PullCertumReviewEvents::probe($cert->order_id, $upstream, $source);
            $selected[$upstream] = true;
            if (count($selected) === $limit) {
                $next = $cert->id;
                break;
            }
        }
        if ($next === $after) {
            return $selected;
        }
        DB::transaction(function () use ($source, $revision, $checkpoint, $next) {
            if (ReviewState::sourceCurrent($source, $revision)) {
                DB::table('certum_review_cursors')->updateOrInsert($checkpoint, [
                    'source' => $source, 'upstream_order_id' => 0, 'local_order_id' => 0,
                    'after' => $next,
                ]);
            }
        }, 3);

        return $selected;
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

        return $from < $until && $until <= now('UTC')->format('Y-m-d H:i:s.u')
            && $from >= Carbon::parse($until, 'UTC')->subDays(30)->format('Y-m-d H:i:s.u') ? [$from, $until] : null;
    }

    /** @param Builder<Cert> $certs */
    private function historical(ReviewPull $pull, Builder $certs, string $source, array $window, bool $repair): int
    {
        $revision = ReviewState::sourceRevision();
        $scope = $repair ? ['repair-scan', $source, $window, $this->option('repair-order')] : ['historical-scan', $source, $window];
        $checkpoint = ['stream' => ReviewEvent::hash($scope)];
        $cursor = DB::table('certum_review_cursors')->where($checkpoint);
        $after = (int) (clone $cursor)->value('after');

        foreach ($certs->where('id', '>', $after)->lazyById(100) as $cert) {
            if (($upstream = ReviewSource::upstreamOrderId($cert->api_id)) !== null) {
                $budget = 25;
                do {
                    $result = $pull->page($cert->order_id, $upstream, $window, $source, $revision, $repair);
                } while ($result === 'more' && --$budget > 0);
                if (in_array($result, ['unavailable', 'more'], true)) {
                    $this->error('补拉未完成，已保留进度。订单 '.$cert->order_id);

                    return self::FAILURE;
                }
            }
            $saved = DB::transaction(function () use ($source, $revision, $checkpoint, $cert) {
                if (! ReviewState::sourceCurrent($source, $revision)) {
                    return false;
                }
                DB::table('certum_review_cursors')->updateOrInsert($checkpoint, [
                    'source' => $source, 'upstream_order_id' => 0, 'local_order_id' => 0, 'after' => $cert->id,
                ]);

                return true;
            }, 3);
            if (! $saved) {
                return self::FAILURE;
            }
        }
        $cursor->delete();

        return self::SUCCESS;
    }
}
