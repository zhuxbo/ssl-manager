<?php

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

uses()->group('database');

beforeEach(function () {
    Cache::flush();
});

afterEach(function () {
    Cache::flush();
});

function findBackgroundScheduledEvent(string $command): ?Event
{
    /** @var Schedule $schedule */
    $schedule = app(Schedule::class);

    return collect($schedule->events())
        ->first(fn (Event $e) => str_contains((string) ($e->command ?? ''), $command));
}

test('业务、维护与网络监控调度命令统一走 runInBackground，避免慢任务阻塞同分钟调度', function (string $command) {
    $event = findBackgroundScheduledEvent($command);

    expect($event)->not->toBeNull("未找到 schedule 事件: $command")
        ->and($event->runInBackground)->toBeTrue("命令应启用 runInBackground: $command");
})->with([
    'schedule:validate',
    'schedule:sync',
    'schedule:expire',
    'logs:purge',
    'schedule:purge',
    'delegation:cleanup',
    'delegation:check',
    'schedule:auto-renew',
    'schedule:deploy-failure-reminder',
    'schedule:balance-forecast',
    'schedule:backup',
    'finance:audit',
    'schedule:reconcile-pending',
    'schedule:sweep-stale-tasks',
    'schedule:reconcile-acme',
    'schedule:sweep-orphan-orders',
    'schedule:ca-healthcheck',
    'schedule:payment-health',
    'schedule:clock-check',
    'schedule:failed-jobs-check',
    'queue:prune-failed',
]);

test('schedule:validate 保持无外层 withoutOverlapping（沿用内部 RuntimeCache::lock）', function () {
    $event = findBackgroundScheduledEvent('schedule:validate');

    expect($event)->not->toBeNull()
        ->and($event->withoutOverlapping)->toBeFalse();
});

test('自愈与心跳命令保持前台同步执行', function (string $command) {
    $event = findBackgroundScheduledEvent($command);

    expect($event)->not->toBeNull("未找到 schedule 事件: $command")
        ->and($event->runInBackground)->toBeFalse("命令不应启用 runInBackground: $command");
})->with([
    'upgrade:watchdog',
    'schedule:heartbeat',
]);

test('后台命令非零退出时 schedule:finish 释放互斥锁并触发 onFailure 日志', function () {
    $event = findBackgroundScheduledEvent('schedule:auto-renew');
    expect($event)->not->toBeNull()
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->mutex->create($event))->toBeTrue()
        ->and($event->mutex->exists($event))->toBeTrue();

    Log::spy();

    $this->artisan('schedule:finish', [
        'id' => $event->mutexName(),
        'code' => 1,
    ])->assertSuccessful();

    expect($event->mutex->exists($event))->toBeFalse();
    Log::shouldHaveReceived('error')
        ->withArgs(fn ($msg) => str_contains((string) $msg, 'schedule.failed') && str_contains((string) $msg, 'schedule:auto-renew'))
        ->once();
});

test('后台命令零退出时 schedule:finish 释放互斥锁且不触发 onFailure 日志', function () {
    $event = findBackgroundScheduledEvent('schedule:auto-renew');
    expect($event)->not->toBeNull()
        ->and($event->mutex->create($event))->toBeTrue()
        ->and($event->mutex->exists($event))->toBeTrue();

    Log::spy();

    $this->artisan('schedule:finish', [
        'id' => $event->mutexName(),
        'code' => 0,
    ])->assertSuccessful();

    expect($event->mutex->exists($event))->toBeFalse();
    Log::shouldNotHaveReceived('error');
});

test('schedule:validate 后台非零退出时 schedule:finish 仍触发 onFailure 日志', function () {
    $event = findBackgroundScheduledEvent('schedule:validate');
    expect($event)->not->toBeNull();

    Log::spy();

    $this->artisan('schedule:finish', [
        'id' => $event->mutexName(),
        'code' => 1,
    ])->assertSuccessful();

    Log::shouldHaveReceived('error')
        ->withArgs(fn ($msg) => str_contains((string) $msg, 'schedule.failed') && str_contains((string) $msg, 'schedule:validate'))
        ->once();
});
