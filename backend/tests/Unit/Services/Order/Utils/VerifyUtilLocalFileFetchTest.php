<?php

use App\Services\Delegation\DnsResolver;
use App\Services\Order\Utils\VerifyUtil;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 本机读取 HTTP DCV 文件时的出站请求选项。
 *
 * 连接必须固定到已检查过的公网 IP（curl 不再自行解析），并且不能走 Guzzle 的流式处理：
 * 流式请求交给 PHP 流处理器，curl 选项会被静默忽略，地址固定就失效了。
 */
uses(TestCase::class);

/**
 * 把 DNS 解析换成固定答案，测试不访问真实 DNS。
 *
 * @param  array<string, list<string>>  $answers  主机名 => A 记录
 */
function stubDcvDns(array $answers): void
{
    app()->instance(DnsResolver::class, new class($answers) extends DnsResolver
    {
        public function __construct(private readonly array $answers) {}

        public function ipv4Addresses(string $host): array
        {
            return $this->answers[$host] ?? [];
        }
    });
}

function dcvRequestOptions(string $url, string $domain, string $method = 'file'): ?array
{
    return (new ReflectionMethod(VerifyUtil::class, 'publicValidationRequestOptions'))->invoke(null, $url, $domain, $method);
}

test('域名请求固定连接到检查过的第一个 IP，禁止重定向，且不走流式处理', function () {
    stubDcvDns(['example.com' => ['8.8.8.8', '1.1.1.1']]);

    $options = dcvRequestOptions('https://example.com/.well-known/pki-validation/a.txt', 'example.com');

    expect($options)->not->toHaveKey('stream')
        ->and($options['allow_redirects'])->toBeFalse()
        ->and($options['curl'][CURLOPT_RESOLVE])->toBe(['example.com:443:8.8.8.8'])
        ->and($options['curl'][CURLOPT_NOPROGRESS])->toBeFalse()
        ->and($options['curl'][CURLOPT_XFERINFOFUNCTION])->toBeCallable();
});

test('下载超过 8KB 时进度回调要求中断，未超过时继续', function () {
    stubDcvDns(['example.com' => ['8.8.8.8']]);
    $progress = dcvRequestOptions('http://example.com/a.txt', 'example.com')['curl'][CURLOPT_XFERINFOFUNCTION];

    expect($progress(null, 0, 0))->toBe(0)
        ->and($progress(null, 0, 8192))->toBe(0)
        ->and($progress(null, 0, 8193))->toBe(1);
});

test('公网 IP 字面量无需固定解析，但同样限制大小', function () {
    $options = dcvRequestOptions('http://8.8.8.8/a.txt', '8.8.8.8');

    expect($options['curl'])->not->toHaveKey(CURLOPT_RESOLVE)
        ->and($options['curl'][CURLOPT_XFERINFOFUNCTION])->toBeCallable()
        ->and($options)->not->toHaveKey('stream');
});

test('任一 A 记录是内网地址或没有 A 记录时不发请求', function (array $answers) {
    stubDcvDns($answers);

    expect(dcvRequestOptions('http://example.com/a.txt', 'example.com'))->toBeNull();
})->with([
    '混有内网地址' => [['example.com' => ['8.8.8.8', '10.0.0.5']]],
    '只有 loopback' => [['example.com' => ['127.0.0.1']]],
    '无 A 记录' => [[]],
]);

test('verifyFileValidationLocal 发出的请求带着固定解析，内容一致时判定通过', function () {
    stubDcvDns(['example.com' => ['8.8.8.8']]);
    $captured = [];
    Http::fake(function ($request, array $options) use (&$captured) {
        $captured[] = [
            'url' => (string) $request->url(),
            'resolve' => $options['curl'][CURLOPT_RESOLVE] ?? null,
            'stream' => $options['stream'] ?? false,
        ];

        return Http::response("expected-token\n", 200);
    });

    $ok = VerifyUtil::verifyFileValidationLocal([
        'link' => 'http://example.com/.well-known/pki-validation/a.txt',
        'content' => 'expected-token',
        'domain' => 'example.com',
    ], 'http');

    expect($ok)->toBeTrue()
        ->and($captured)->toBe([[
            'url' => 'http://example.com/.well-known/pki-validation/a.txt',
            'resolve' => ['example.com:80:8.8.8.8'],
            'stream' => false,
        ]]);
});
