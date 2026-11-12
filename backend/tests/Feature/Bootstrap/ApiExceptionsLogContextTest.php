<?php

use App\Bootstrap\ApiExceptions;
use App\Http\Controllers\User\OrderController;
use App\Models\ErrorLog;
use App\Services\LogBuffer;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Request;

beforeEach(fn () => LogBuffer::clear());

afterEach(function () {
    LogBuffer::clear();
    (new ReflectionProperty(app(), 'isRunningInConsole'))->setValue(app(), true);
});

test('Web 异常记录当前 controller module 和 action', function () {
    (new ReflectionProperty(app(), 'isRunningInConsole'))->setValue(app(), false);

    $request = HttpRequest::create('/api/order/revalidate/1', 'POST');
    $route = new Route(['POST'], 'api/order/revalidate/{id}', [
        'controller' => OrderController::class.'@revalidate',
    ]);
    $request->setRouteResolver(fn () => $route);
    Request::swap($request);

    (new ApiExceptions)->logException(new RuntimeException('temporary failure'));
    LogBuffer::flush();

    expect(ErrorLog::query()->latest('id')->first())
        ->module->toBe('Order')
        ->action->toBe('revalidate');
});

test('CLI 异常记录 Console module 和命令 action', function () {
    $_SERVER['argv'] = ['artisan', 'schedule:purge'];

    (new ApiExceptions)->logException(new RuntimeException('purge failure'));
    LogBuffer::flush();

    expect(ErrorLog::query()->latest('id')->first())
        ->module->toBe('Console')
        ->action->toBe('schedule:purge');
});

test('CLI 超长中文参数按字节截断时不切开 UTF-8 字符，错误日志仍能写入', function () {
    $originalArgv = $_SERVER['argv'] ?? null;
    // "artisan x " 占 10 字节，每个汉字 3 字节：第 1997 字节落在汉字中间。
    $_SERVER['argv'] = ['artisan', 'x', str_repeat('中', 700)];
    expect(mb_check_encoding(substr(implode(' ', $_SERVER['argv']), 0, 1997), 'UTF-8'))->toBeFalse();

    try {
        (new ApiExceptions)->logException(new RuntimeException('long argv failure'));
        LogBuffer::flush();
    } finally {
        $_SERVER['argv'] = $originalArgv;
    }

    $log = ErrorLog::query()->where('message', 'long argv failure')->first();
    expect($log)->not->toBeNull()
        ->and(mb_check_encoding($log->url, 'UTF-8'))->toBeTrue()
        ->and(strlen($log->url))->toBeLessThanOrEqual(2000)
        ->and($log->url)->toStartWith('artisan x 中')
        ->and($log->url)->toEndWith('中...');
});

test('超长中文异常消息按字节截断时不切开 UTF-8 字符，错误日志仍能写入', function () {
    $_SERVER['argv'] = ['artisan', 'schedule:purge'];
    // "x " 占 2 字节，每个汉字 3 字节：第 997 字节落在汉字中间。
    $message = 'x '.str_repeat('中', 400);
    expect(mb_check_encoding(substr($message, 0, 997), 'UTF-8'))->toBeFalse();

    (new ApiExceptions)->logException(new RuntimeException($message));
    LogBuffer::flush();

    $log = ErrorLog::query()->where('message', 'like', 'x 中%')->first();
    expect($log)->not->toBeNull()
        ->and(mb_check_encoding($log->message, 'UTF-8'))->toBeTrue()
        ->and(strlen($log->message))->toBeLessThanOrEqual(1000)
        ->and($log->message)->toEndWith('中...');
});
