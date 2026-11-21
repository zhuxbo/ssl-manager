<?php

use App\Services\LogBuffer;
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

class ReferRecoverySdk extends Sdk
{
    public array $history = [];

    public array $configs = [];

    private HandlerStack $handler;

    /** @var array<int, float> */
    private array $clock;

    private float $lastTime = 1000.0;

    /**
     * @param  array<int, array|Response|Throwable>  $responses
     * @param  array<int, float>  $clock  每次 now() 返回的时间戳（秒）；耗尽后保持最后一次值
     */
    public function __construct(array $responses, array $clock = [])
    {
        $queue = array_map(
            fn ($response) => is_array($response)
                ? new Response(200, [], (string) json_encode($response))
                : $response,
            $responses
        );
        $this->handler = HandlerStack::create(new MockHandler($queue));
        $this->handler->push(Middleware::history($this->history));
        $this->clock = $clock;
    }

    protected function makeClient(array $config = []): Client
    {
        $this->configs[] = $config;

        return new Client(['handler' => $this->handler] + $config);
    }

    protected function now(): float
    {
        if ($this->clock !== []) {
            $this->lastTime = array_shift($this->clock);
        }

        return $this->lastTime;
    }
}

function referRecoveryApi(ReferRecoverySdk $sdk): Api
{
    $api = new Api;
    (new ReflectionProperty(Api::class, 'sdk'))->setValue($api, $sdk);

    return $api;
}

function referRecoveryParams(): array
{
    return [
        'refer_id' => 'stable-refer', 'product_api_id' => 'test-product',
        'period' => 12, 'plus' => 0, 'csr' => 'original-csr',
        'alternative_names' => 'example.com', 'dcv' => ['method' => 'dns'],
        'contact' => [], 'last_api_id' => 'previous-order',
    ];
}

beforeEach(function () {
    Cache::put('setting:group_name:ca', ['url' => 'https://upstream.test/api/v2', 'token' => 'tok'], 60);
    LogBuffer::clear();
});
afterEach(fn () => LogBuffer::clear());

test('正常提交直接走 new/renew/reissue，不前置调用 get-order-id-by-refer-id', function (string $action) {
    $sdk = new ReferRecoverySdk([
        ['code' => 1, 'data' => ['order_id' => 'submitted', 'dcv' => null, 'validation' => null]],
    ]);
    $result = referRecoveryApi($sdk)->$action(referRecoveryParams());
    parse_str((string) $sdk->history[0]['request']->getBody(), $body);

    expect($result['code'])->toBe(1)
        ->and($result['data']['api_id'])->toBe('submitted')
        ->and($result['recovered'])->toBeFalse()
        ->and($sdk->history)->toHaveCount(1)
        ->and($sdk->history[0]['request']->getMethod())->toBe('POST')
        ->and($sdk->history[0]['request']->getUri()->getPath())->toBe('/api/v2/'.$action)
        ->and($body['refer_id'])->toBe('stable-refer')
        ->and($body['csr'])->toBe('original-csr')
        ->and($sdk->configs[0]['timeout'])->toBe(45);
})->with(['new', 'renew', 'reissue']);

test('明确业务、鉴权、占位或 WAF 拒绝不触发 get-order-id-by-refer-id', function (mixed $response) {
    $sdk = new ReferRecoverySdk([$response]);
    $result = referRecoveryApi($sdk)->new(referRecoveryParams());

    expect($result['code'])->toBe(0)
        ->and($sdk->history)->toHaveCount(1)
        ->and($sdk->history[0]['request']->getUri()->getPath())->toBe('/api/v2/new');
})->with([
    'Unauthorized' => [['code' => 0, 'msg' => 'Unauthorized']],
    '订单处理中占位' => [['code' => 0, 'msg' => '订单处理中，请稍后重试']],
    '业务校验失败' => [['code' => 0, 'msg' => '域名格式错误']],
    'WAF 403' => [new Response(403, [], '<title>网站防火墙</title>')],
    '400 Bad Request' => [new Response(400, [], json_encode(['code' => 0, 'msg' => 'Bad request']))],
]);

test('收到 Refer id 冲突时按需反查并认领有效订单', function (string $action, string $status, mixed $conflict) {
    $sdk = new ReferRecoverySdk(
        [
            $conflict,
            ['code' => 1, 'data' => ['order_id' => 'existing-order']],
            ['code' => 1, 'data' => ['status' => $status, 'csr' => "original-csr\r\n", 'cert_apply_status' => 2, 'dcv' => null, 'validation' => null]],
        ],
        [1000.0, 1000.2, 1000.5]
    );
    $result = referRecoveryApi($sdk)->$action(referRecoveryParams());

    expect($result['code'])->toBe(1)
        ->and($result['data']['api_id'])->toBe('existing-order')
        ->and($result['recovered'])->toBeTrue()
        ->and(array_map(fn ($h) => $h['request']->getMethod(), $sdk->history))->toBe(['POST', 'GET', 'GET'])
        ->and($sdk->history[0]['request']->getUri()->getPath())->toBe('/api/v2/'.$action)
        ->and($sdk->history[1]['request']->getUri()->getPath())->toBe('/api/v2/get-order-id-by-refer-id')
        ->and($sdk->history[1]['request']->getUri()->getQuery())->toBe('refer_id=stable-refer')
        ->and($sdk->history[2]['request']->getUri()->getPath())->toBe('/api/v2/get')
        ->and($sdk->history[2]['request']->getUri()->getQuery())->toBe('order_id=existing-order');
})
    ->with(['new', 'renew', 'reissue'])
    ->with(['processing', 'approving', 'active'])
    ->with([
        '200 Refer id already exists' => [['code' => 0, 'msg' => 'Refer id already exists']],
        'HTTP 409' => [new Response(409, [], (string) json_encode(['code' => 0, 'msg' => 'Refer id already exists']))],
        'refer_id 唯一校验错误' => [['code' => 0, 'msg' => '参数错误', 'errors' => ['refer_id' => ['参考ID 已经存在']]]],
    ]);

test('超时或网关中断且仍有锁内预算时按需反查恢复', function (mixed $failure) {
    $sdk = new ReferRecoverySdk(
        [
            $failure,
            ['code' => 1, 'data' => ['order_id' => 'existing-order']],
            ['code' => 1, 'data' => ['status' => 'active', 'csr' => 'original-csr', 'cert_apply_status' => 2]],
        ],
        [1000.0, 1015.0, 1016.0]
    );
    $result = referRecoveryApi($sdk)->reissue(referRecoveryParams());

    expect($result['code'])->toBe(1)
        ->and($result['data']['api_id'])->toBe('existing-order')
        ->and($result['recovered'])->toBeTrue()
        ->and($sdk->history)->toHaveCount(3)
        ->and($sdk->configs[1]['timeout'])->toBe(5)
        ->and($sdk->configs[2]['timeout'])->toBe(29);
})->with([
    'ConnectException' => [new ConnectException('cURL error 28', new Request('POST', 'https://upstream.test/api/v2/reissue'))],
    'RequestException' => [new RequestException('reset by peer', new Request('POST', 'https://upstream.test/api/v2/reissue'))],
    'HTTP 502' => [new Response(502, [], 'Bad Gateway')],
    'HTTP 503' => [new Response(503, [], 'Service Unavailable')],
    'HTTP 504' => [new Response(504, [], 'Gateway Timeout')],
]);

test('不确定失败反查未找到订单时保留原始提交错误', function (array $lookup) {
    $sdk = new ReferRecoverySdk(
        [
            new Response(504, [], 'Gateway Timeout'),
            $lookup,
        ],
        [1000.0, 1010.0]
    );
    $result = referRecoveryApi($sdk)->new(referRecoveryParams());

    expect($result['code'])->toBe(0)
        ->and($result['msg'])->toBe('Http status code 504')
        ->and($sdk->history)->toHaveCount(2);
})->with([
    'Refer id not found' => [['code' => 0, 'msg' => 'Refer id not found']],
    '订单处理中' => [['code' => 0, 'msg' => '订单处理中，请稍后重试']],
    '反查超时' => [['code' => 0, 'msg' => '上游连接超时，请稍后重试']],
]);

test('锁内 45s 墙钟预算按已消耗时长严格扣减，耗尽时不再反查', function () {
    // 场景 1：POST 耗满 45s 超时，无剩余预算，不发反查请求
    $exhausted = new ReferRecoverySdk(
        [new ConnectException('cURL error 28', new Request('POST', 'https://upstream.test/api/v2/new'))],
        [1000.0, 1045.0]
    );
    $res1 = referRecoveryApi($exhausted)->new(referRecoveryParams());
    expect($res1['code'])->toBe(0)
        ->and($res1['msg'])->toBe('上游连接超时，请稍后重试')
        ->and($exhausted->history)->toHaveCount(1);

    // 场景 2：POST 耗 38s 返回冲突，lookup 耗 2s，则 lookup=5s、get=5s，总墙钟 <= 45s
    $tight = new ReferRecoverySdk(
        [
            ['code' => 0, 'msg' => 'Refer id already exists'],
            ['code' => 1, 'data' => ['order_id' => 'existing-order']],
            ['code' => 1, 'data' => ['status' => 'processing', 'csr' => 'original-csr']],
        ],
        [1000.0, 1038.0, 1040.0]
    );
    $res2 = referRecoveryApi($tight)->new(referRecoveryParams());
    expect($res2['code'])->toBe(1)
        ->and($res2['recovered'])->toBeTrue()
        ->and($tight->configs[0]['timeout'])->toBe(45)
        ->and($tight->configs[1]['timeout'])->toBe(5)
        ->and($tight->configs[2]['timeout'])->toBe(5);
});

test('冲突反查返回异常或缺少订单号时不认领', function (array $lookup) {
    $sdk = new ReferRecoverySdk(
        [
            ['code' => 0, 'msg' => 'Refer id already exists'],
            $lookup,
        ],
        [1000.0, 1000.2]
    );
    $result = referRecoveryApi($sdk)->reissue(referRecoveryParams());

    expect($result['code'])->toBe(0)->and($sdk->history)->toHaveCount(2);
})->with([
    [['code' => 0, 'msg' => '上游连接超时，请稍后重试']],
    [['code' => 0, 'msg' => 'Unauthorized']],
    [['code' => 0, 'msg' => '重签提交结果待核查，请联系管理员']],
    [['code' => 1, 'data' => []]],
]);

test('已找到订单但读取失败、终态或 CSR 不一致时不认领', function (array $details) {
    $sdk = new ReferRecoverySdk(
        [
            ['code' => 0, 'msg' => 'Refer id already exists'],
            ['code' => 1, 'data' => ['order_id' => 'existing-order']],
            $details,
        ],
        [1000.0, 1000.2, 1000.5]
    );
    $result = referRecoveryApi($sdk)->reissue(referRecoveryParams());

    expect($result['code'])->toBe(0)->and($sdk->history)->toHaveCount(3);
})->with([
    [['code' => 0, 'msg' => 'CA 内部错误，请联系管理员']],
    [['code' => 1, 'data' => ['status' => 'cancelled', 'csr' => 'original-csr']]],
    [['code' => 1, 'data' => ['status' => 'revoked', 'csr' => 'original-csr']]],
    [['code' => 1, 'data' => ['status' => 'active', 'csr' => 'different-csr']]],
    [['code' => 1, 'data' => ['status' => 'active']]],
    [['code' => 1, 'data' => []]],
]);

test('无 DCV 产品冲突认领也保留同步标记', function (string $type) {
    $sdk = new ReferRecoverySdk(
        [
            ['code' => 0, 'msg' => 'Refer id already exists'],
            ['code' => 1, 'data' => ['order_id' => 'existing-order']],
            ['code' => 1, 'data' => ['status' => 'approving', 'csr' => 'original-csr']],
        ],
        [1000.0, 1000.2, 1000.5]
    );
    $params = referRecoveryParams() + ['product_type' => $type, 'email' => 'test@example.com'];
    $result = referRecoveryApi($sdk)->new($params);

    expect($result['recovered'])->toBeTrue()->and($result['data']['api_id'])->toBe('existing-order');
})->with(['smime', 'codesign', 'docsign']);

test('空 refer_id 不发请求', function () {
    $sdk = new ReferRecoverySdk([]);
    $params = referRecoveryParams();
    $params['refer_id'] = '';
    expect(referRecoveryApi($sdk)->reissue($params)['code'])->toBe(0)
        ->and($sdk->history)->toBeEmpty();
});
