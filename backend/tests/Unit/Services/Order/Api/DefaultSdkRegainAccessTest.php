<?php

declare(strict_types=1);

use App\Services\Order\Api\default\Api;
use App\Services\Order\Api\default\Sdk;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    Cache::put('setting:group_name:ca', ['url' => 'https://upstream.test/api/v2', 'token' => 'tok'], 60);
});

afterEach(function () {
    Mockery::close();
});

function makeRegainAccessSdk(array $queue, array &$history = []): Sdk
{
    return new class($queue, $history) extends Sdk
    {
        /** @var array<int, mixed> */
        private array $queue;

        /** @var array<int, array<string, mixed>> */
        private array $history;

        public function __construct(array $queue, array &$history)
        {
            $this->queue = $queue;
            $this->history = &$history;
        }

        protected function makeClient(array $config = []): Client
        {
            $stack = HandlerStack::create(new MockHandler($this->queue));
            $stack->push(Middleware::history($this->history));

            return new Client(['handler' => $stack]);
        }
    };
}

test('default Sdk::regainAccess 以 POST 表单提交 order_id 到 regain-access', function () {
    $history = [];
    $sdk = makeRegainAccessSdk([
        new Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['code' => 1])),
    ], $history);

    $result = $sdk->regainAccess('UP-998');

    expect($result['code'])->toBe(1)
        ->and($result)->not->toHaveKey('delivery_unknown')
        ->and($history)->toHaveCount(1)
        ->and($history[0]['request']->getMethod())->toBe('POST')
        ->and((string) $history[0]['request']->getUri())->toBe('https://upstream.test/api/v2/regain-access')
        ->and((string) $history[0]['request']->getBody())->toBe('order_id=UP-998');
});

test('default Sdk::regainAccess 明确业务错误或 4xx 不标记 delivery_unknown', function (Response $response) {
    $history = [];
    $sdk = makeRegainAccessSdk([$response], $history);

    $result = $sdk->regainAccess('UP-400');

    expect($result['code'])->toBe(0)
        ->and($result)->not->toHaveKey('delivery_unknown');
})->with([
    '业务拒绝' => [new Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['code' => 0, 'msg' => '此订单不支持发送重新激活邮件']))],
    'HTTP 400' => [new Response(400, [], 'bad request')],
    'HTTP 429' => [new Response(429, [], 'too many requests')],
]);

test('default Sdk::regainAccess 超时、连接异常、5xx 或非 JSON 响应标记 delivery_unknown', function (mixed $outcome) {
    $history = [];
    $sdk = makeRegainAccessSdk([$outcome], $history);

    $result = $sdk->regainAccess('UP-502');

    expect($result['code'])->toBe(0)
        ->and($result['delivery_unknown'] ?? false)->toBeTrue();
})->with([
    '上游 Manager 受理结果未知' => [new Response(200, [], (string) json_encode(['code' => 0, 'msg' => '上游连接超时，请稍后重试']))],
    'ConnectException' => [new ConnectException('cURL error 28', new Request('POST', 'https://upstream.test/api/v2/regain-access'))],
    'RequestException' => [new RequestException('network error', new Request('POST', 'https://upstream.test/api/v2/regain-access'))],
    'HTTP 500' => [new Response(500, [], '')],
    'HTTP 502' => [new Response(502, [], '')],
    'HTTP 504' => [new Response(504, [], '')],
    'HTTP 200 非 JSON' => [new Response(200, [], '<html>ok</html>')],
]);

test('default Api::regainAccess 把 api_id 透传给 Sdk', function () {
    $sdk = Mockery::mock(Sdk::class);
    $sdk->shouldReceive('regainAccess')
        ->once()
        ->with('UP-123')
        ->andReturn(['code' => 1]);

    $api = new Api;
    (function () use ($sdk) {
        $this->sdk = $sdk;
    })->call($api);

    expect($api->regainAccess('UP-123'))->toBe(['code' => 1]);
});
