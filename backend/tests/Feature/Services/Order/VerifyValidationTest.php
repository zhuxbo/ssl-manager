<?php

use App\Models\Setting;
use App\Models\SettingGroup;
use App\Services\Delegation\DnsResolver;
use App\Services\Order\Utils\VerifyUtil;
use GuzzleHttp\Psr7\PumpStream;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** 配置 site.dnsTools URL 列表 */
function setDnsToolsUrls(array $urls): void
{
    $group = SettingGroup::firstOrCreate(['name' => 'site'], ['title' => '站点', 'weight' => 1]);
    Setting::updateOrCreate(
        ['group_id' => $group->id, 'key' => 'dnsTools'],
        ['type' => 'array', 'value' => $urls, 'weight' => 0]
    );
    Setting::clearGroupCache($group->id);
    Cache::flush();
}

/** 注入 DnsResolver 桩：txt/cname 返回指定值 */
function stubDnsResolver(array $txt = [], array $cname = []): void
{
    $mock = Mockery::mock(DnsResolver::class);
    $mock->shouldReceive('queryRecords')->andReturnUsing(fn ($host, $type) => array_map(
        fn ($value) => ['name' => $host, 'type' => $type, 'value' => $value],
        $type === 'TXT' ? $txt : $cname,
    ));
    app()->instance(DnsResolver::class, $mock);
}

beforeEach(function () {
    setDnsToolsUrls(['http://dnstool1.test', 'http://dnstool2.test']);
});

afterEach(function () {
    Mockery::close();
});

// 1. dnsTools 全连接异常 + 本地 DNS 命中期望 TXT → code=1（走 revalidate 自愈）+ dns_tools_down
test('dnsTools 全挂 + 本地 DNS 命中 → code=1 且带 dns_tools_down（infra 挂但本地兜底）', function () {
    Http::preventStrayRequests();
    Http::fake([
        'dnstool1.test/*' => fn () => throw new ConnectionException('conn fail 1'),
        'dnstool2.test/*' => fn () => throw new ConnectionException('conn fail 2'),
    ]);
    stubDnsResolver(txt: ['expected-token']);

    $validation = [
        ['domain' => 'example.com', 'method' => 'txt', 'host' => '_dnsauth.example.com', 'value' => 'expected-token'],
    ];

    $result = VerifyUtil::verifyValidation($validation);

    expect($result['code'])->toBe(1)
        ->and($result['dns_tools_down'] ?? false)->toBeTrue();
});

// 2. dnsTools 全挂 + 本地不可判定（stub 空）→ code=0 + dns_tools_down=true
test('dnsTools 全挂 + 本地不可判定 → code=0 且 dns_tools_down=true', function () {
    Http::preventStrayRequests();
    Http::fake([
        'dnstool1.test/*' => fn () => throw new ConnectionException('conn fail 1'),
        'dnstool2.test/*' => fn () => throw new ConnectionException('conn fail 2'),
    ]);
    stubDnsResolver(txt: []); // 本地未命中

    $validation = [
        ['domain' => 'example.com', 'method' => 'txt', 'host' => '_dnsauth.example.com', 'value' => 'expected-token'],
    ];

    $result = VerifyUtil::verifyValidation($validation);

    expect($result['code'])->toBe(0)
        ->and($result['dns_tools_down'] ?? false)->toBeTrue();
});

// 3. 5xx 故障转移：首节点 500 + 合法 JSON 体、次节点 200+code=1 → 结果取自次节点（不采信 5xx 响应体）
test('5xx 故障转移：首节点 500 被跳过，取次节点 200 结果', function () {
    Http::preventStrayRequests();
    Http::fake([
        'dnstool1.test/*' => Http::response(['code' => 1, 'data' => ['records' => [['name' => '_dnsauth.example.com', 'type' => 'TXT', 'value' => 'tok']]]], 500),
        'dnstool2.test/*' => Http::response(['code' => 1, 'data' => ['records' => [['name' => '_dnsauth.example.com', 'type' => 'TXT', 'value' => 'tok']]]], 200),
    ]);

    $validation = [
        ['domain' => 'example.com', 'method' => 'txt', 'host' => '_dnsauth.example.com', 'value' => 'tok'],
    ];

    $result = VerifyUtil::verifyValidation($validation);

    // 取自次节点（200），5xx 节点响应体不被采信；无 infra-down（有节点应答）
    expect($result['code'])->toBe(1)
        ->and(Http::recorded())->toHaveCount(2)
        ->and($result['dns_tools_down'] ?? false)->toBeFalse();
});

test('dnsTools 首节点未通过时继续轮询，采用下一节点成功结果', function () {
    Http::preventStrayRequests();
    Http::fake([
        'dnstool1.test/*' => Http::response(['code' => 0, 'msg' => 'DNS 未就绪', 'errors' => []], 200),
        'dnstool2.test/*' => Http::response(['code' => 1, 'data' => ['records' => [['name' => '_dnsauth.example.com', 'type' => 'TXT', 'value' => 'tok']]]], 200),
    ]);

    $validation = [
        ['domain' => 'example.com', 'method' => 'txt', 'host' => '_dnsauth.example.com', 'value' => 'tok'],
    ];

    $result = VerifyUtil::verifyValidation($validation);

    expect($result['code'])->toBe(1)
        ->and(Http::recorded())->toHaveCount(2)
        ->and($result['dns_tools_down'] ?? false)->toBeFalse();
});

test('dnsTools 均返回未通过但本地实时命中时采用本地结果', function () {
    Http::preventStrayRequests();
    Http::fake([
        'dnstool1.test/*' => Http::response(['code' => 0, 'msg' => '节点一缓存未更新', 'errors' => []], 200),
        'dnstool2.test/*' => Http::response(['code' => 1, 'data' => ['records' => []]], 200),
    ]);
    stubDnsResolver(txt: ['tok']);

    $result = VerifyUtil::verifyValidation([[
        'domain' => 'example.com',
        'method' => 'txt',
        'host' => '_dnsauth.example.com',
        'value' => 'tok',
    ]]);

    expect($result['code'])->toBe(1)
        ->and($result['dns_tools_down'] ?? false)->toBeFalse();
});

// dnsTools 有应答且本地也未命中 → 保留远端未通过结果，不打 infra-down 标记。
test('dnsTools 均未通过且本地未命中 → code=0 无 dns_tools_down 标记', function () {
    Http::preventStrayRequests();
    Http::fake([
        'dnstool1.test/*' => Http::response(['code' => 0, 'msg' => '节点一未就绪', 'errors' => []], 200),
        'dnstool2.test/*' => Http::response(['code' => 1, 'data' => ['records' => []]], 200),
    ]);
    stubDnsResolver(txt: []);

    $result = VerifyUtil::verifyValidation([[
        'domain' => 'example.com',
        'method' => 'txt',
        'host' => '_dnsauth.example.com',
        'value' => 'tok',
    ]]);

    expect($result['code'])->toBe(0)
        ->and($result['msg'])->toContain('_dnsauth.example.com')
        ->and($result['dns_tools_down'] ?? false)->toBeFalse();
});

test('dnsTools 未配置时直接本地检测且不标记基础设施故障', function () {
    setDnsToolsUrls([]);
    Http::preventStrayRequests();
    Http::fake();

    $mock = Mockery::mock(DnsResolver::class);
    $mock->shouldReceive('queryRecords')
        ->twice()
        ->with('_dnsauth.example.com', 'TXT')
        ->andReturn([['name' => '_dnsauth.example.com', 'type' => 'TXT', 'value' => 'expected-token']]);
    app()->instance(DnsResolver::class, $mock);

    $validation = [
        ['domain' => 'example.com', 'method' => 'txt', 'host' => '_dnsauth.example.com', 'value' => 'expected-token'],
    ];

    $first = VerifyUtil::verifyValidation($validation);
    $second = VerifyUtil::verifyValidation($validation);

    expect($first['code'])->toBe(1)
        ->and($first['msg'])->toBe('本地 DCV 验证通过')
        ->and($first['dns_tools_down'] ?? false)->toBeFalse()
        ->and($second['code'])->toBe(1)
        ->and($second['dns_tools_down'] ?? false)->toBeFalse();
    Http::assertNothingSent();
});

test('dnsTools 未配置且本地未命中时正常返回待验证而非节点故障', function () {
    setDnsToolsUrls([]);
    Http::preventStrayRequests();
    Http::fake();
    stubDnsResolver(txt: []);

    $result = VerifyUtil::verifyValidation([[
        'domain' => 'example.com',
        'method' => 'txt',
        'host' => '_dnsauth.example.com',
        'value' => 'expected-token',
    ]]);

    expect($result['code'])->toBe(0)
        ->and($result['msg'])->toContain('_dnsauth.example.com')
        ->and($result['dns_tools_down'] ?? false)->toBeFalse();
    Http::assertNothingSent();
});

// 5. file 方法由本机直接读取验证文件，dnsTools 全挂时仍可通过
test('dnsTools 全挂 + 本地文件内容命中 → code=1 + dns_tools_down', function () {
    Http::preventStrayRequests();
    Http::fake([
        'dnstool1.test/*' => fn () => throw new ConnectionException('conn fail 1'),
        'dnstool2.test/*' => fn () => throw new ConnectionException('conn fail 2'),
        'http://93.184.216.34/*' => Http::response("line-1\r\nline-2\r\n"),
    ]);

    $validation = [
        [
            'domain' => '93.184.216.34',
            'method' => 'file',
            'name' => 'x.txt',
            'content' => "line-1\nline-2\n",
            'link' => '//93.184.216.34/.well-known/pki-validation/x.txt',
        ],
    ];

    $result = VerifyUtil::verifyValidation($validation);

    expect($result['code'])->toBe(1)
        ->and($result['dns_tools_down'] ?? false)->toBeTrue();
});

test('未配置 dnsTools 时文件检测每次重新请求且发送禁用缓存请求头', function () {
    setDnsToolsUrls([]);
    Http::preventStrayRequests();
    $requestCount = 0;
    Http::fake([
        'http://93.184.216.34/*' => function () use (&$requestCount) {
            $requestCount++;

            return Http::response("line-1\nline-2\n");
        },
    ]);

    $validation = [[
        'domain' => '93.184.216.34',
        'method' => 'http',
        'content' => "line-1\nline-2\n",
        'link' => 'http://93.184.216.34/.well-known/pki-validation/x.txt',
    ]];

    $first = VerifyUtil::verifyValidation($validation);
    $second = VerifyUtil::verifyValidation($validation);

    expect($first['code'])->toBe(1)
        ->and($second['code'])->toBe(1)
        ->and($requestCount)->toBe(2);
    Http::assertSent(fn (Request $request) => $request->hasHeader('Cache-Control', 'no-cache, no-store, max-age=0')
        && $request->hasHeader('Pragma', 'no-cache'));
});

test('本地文件检测有界读取会拼接完整分块响应', function () {
    $chunks = ['line-', "1\nline", "-2\n"];
    $stream = new PumpStream(function () use (&$chunks) {
        return array_shift($chunks) ?? false;
    });
    $method = new ReflectionMethod(VerifyUtil::class, 'readLimitedBody');

    expect($method->invoke(null, $stream, 8192))->toBe("line-1\nline-2\n");
});

test('本地文件检测拒绝超过 8 KiB 的响应', function () {
    setDnsToolsUrls([]);
    Http::preventStrayRequests();
    $oversized = str_repeat('a', 8193);
    Http::fake([
        'https://93.184.216.34/*' => Http::response($oversized),
    ]);

    $result = VerifyUtil::verifyValidation([[
        'domain' => '93.184.216.34',
        'method' => 'https',
        'content' => $oversized,
        'link' => 'https://93.184.216.34/.well-known/pki-validation/x.txt',
    ]]);

    expect($result['code'])->toBe(0)
        ->and($result['dns_tools_down'] ?? false)->toBeFalse();
});

test('dnsTools 全挂 + 本地文件内容不匹配 → code=0 + dns_tools_down', function () {
    Http::preventStrayRequests();
    Http::fake([
        'dnstool1.test/*' => fn () => throw new ConnectionException('conn fail 1'),
        'dnstool2.test/*' => fn () => throw new ConnectionException('conn fail 2'),
        'https://93.184.216.34/*' => Http::response('wrong-content'),
    ]);

    $result = VerifyUtil::verifyValidation([[
        'domain' => '93.184.216.34',
        'method' => 'https',
        'content' => 'expected-content',
        'link' => 'https://93.184.216.34/.well-known/pki-validation/x.txt',
    ]]);

    expect($result['code'])->toBe(0)
        ->and($result['dns_tools_down'] ?? false)->toBeTrue();
});

test('文件本地兜底拒绝私网地址且不发起请求', function () {
    Http::preventStrayRequests();
    Http::fake([
        'dnstool1.test/*' => fn () => throw new ConnectionException('conn fail 1'),
        'dnstool2.test/*' => fn () => throw new ConnectionException('conn fail 2'),
    ]);

    $result = VerifyUtil::verifyValidation([[
        'domain' => '127.0.0.1',
        'method' => 'http',
        'content' => 'expected-content',
        'link' => 'http://127.0.0.1/.well-known/pki-validation/x.txt',
    ]]);

    expect($result['code'])->toBe(0)
        ->and($result['dns_tools_down'] ?? false)->toBeTrue();
    Http::assertNotSent(fn ($request) => str_contains($request->url(), '127.0.0.1'));
});

// 6. 裸前缀 host（_certum 无点，主力 CA 真实形态）→ 本地兜底用 domain 补全成 FQDN 再核对 → code=1
//    修复前：resolver->txt('_certum') 查单标签名恒空 → 恒不命中 → code=0（本地兜底对裸前缀结构性失效）。
test('裸前缀 host txt 用 domain 补全成 FQDN 后命中 → code=1（堵裸前缀结构性失效）', function () {
    Http::preventStrayRequests();
    Http::fake([
        'dnstool1.test/*' => fn () => throw new ConnectionException('down 1'),
        'dnstool2.test/*' => fn () => throw new ConnectionException('down 2'),
    ]);

    // 桩校验 host 实参：仅补全后的 _certum.example.com 命中，裸前缀 _certum 返回空
    $mock = Mockery::mock(DnsResolver::class);
    $mock->shouldReceive('queryRecords')->once()->with('_certum.example.com', 'TXT')
        ->andReturn([['name' => '_certum.example.com', 'type' => 'TXT', 'value' => 'expected-token']]);
    app()->instance(DnsResolver::class, $mock);

    $validation = [
        ['domain' => 'example.com', 'method' => 'txt', 'host' => '_certum', 'value' => 'expected-token'],
    ];

    $result = VerifyUtil::verifyValidation($validation);

    expect($result['code'])->toBe(1)
        ->and($result['dns_tools_down'] ?? false)->toBeTrue();
});

// 7. 裸前缀 host cname 分支同样补全（对称覆盖 cname 路径）
test('裸前缀 host cname 用 domain 补全成 FQDN 后命中 → code=1', function () {
    Http::preventStrayRequests();
    Http::fake([
        'dnstool1.test/*' => fn () => throw new ConnectionException('down 1'),
        'dnstool2.test/*' => fn () => throw new ConnectionException('down 2'),
    ]);

    $mock = Mockery::mock(DnsResolver::class);
    $mock->shouldReceive('queryRecords')->once()->with('_dnsauth.example.com', 'CNAME')
        ->andReturn([['name' => '_dnsauth.example.com', 'type' => 'CNAME', 'value' => 'target.proxy.example.com']]);
    app()->instance(DnsResolver::class, $mock);

    $validation = [
        ['domain' => 'example.com', 'method' => 'cname', 'host' => '_dnsauth', 'value' => 'target.proxy.example.com'],
    ];

    $result = VerifyUtil::verifyValidation($validation);

    expect($result['code'])->toBe(1)
        ->and($result['dns_tools_down'] ?? false)->toBeTrue();
});

// 8. 通配符 domain（*.example.com）补全去掉 *. 前缀 → 命中根域 FQDN
test('裸前缀 host + 通配符 domain 补全去 *. 前缀后命中 → code=1', function () {
    Http::preventStrayRequests();
    Http::fake([
        'dnstool1.test/*' => fn () => throw new ConnectionException('down 1'),
        'dnstool2.test/*' => fn () => throw new ConnectionException('down 2'),
    ]);

    $mock = Mockery::mock(DnsResolver::class);
    $mock->shouldReceive('queryRecords')->once()->with('_certum.example.com', 'TXT')
        ->andReturn([['name' => '_certum.example.com', 'type' => 'TXT', 'value' => 'wild-token']]);
    app()->instance(DnsResolver::class, $mock);

    $validation = [
        ['domain' => '*.example.com', 'method' => 'txt', 'host' => '_certum', 'value' => 'wild-token'],
    ];

    $result = VerifyUtil::verifyValidation($validation);

    expect($result['code'])->toBe(1);
});

// 9. 边界：裸前缀 host 但 domain 缺失 → 无法补全 → 保持不可判定 code=0（不对无意义单标签做查询）
test('裸前缀 host 且 domain 缺失 → 无法补全 → 不可判定 code=0', function () {
    Http::preventStrayRequests();
    Http::fake([
        'dnstool1.test/*' => fn () => throw new ConnectionException('down 1'),
        'dnstool2.test/*' => fn () => throw new ConnectionException('down 2'),
    ]);
    stubDnsResolver(txt: ['expected-token']); // 即便桩对裸前缀返回命中，缺 domain 仍应判不可判定

    $validation = [
        ['method' => 'txt', 'host' => '_certum', 'value' => 'expected-token'], // 无 domain
    ];

    $result = VerifyUtil::verifyValidation($validation);

    expect($result['code'])->toBe(0)
        ->and($result['sync_required'])->toBeTrue();
});

test('Certum 单域 www 从根域查 TXT 并按大小写精确匹配', function (string $value, int $code) {
    setDnsToolsUrls(['http://dnstool1.test']);
    Http::preventStrayRequests();
    Http::fake(['dnstool1.test/*' => Http::response([
        'code' => 1,
        'data' => ['records' => [['type' => 'TXT', 'name' => 'label.proxy.test', 'value' => $value]]],
    ])]);
    $resolver = Mockery::mock(DnsResolver::class);
    $resolver->shouldReceive('queryRecords')->times($code === 1 ? 0 : 1)->with('_certum.example.com', 'TXT')->andReturn([]);
    app()->instance(DnsResolver::class, $resolver);

    $result = VerifyUtil::verifyValidation([[
        'domain' => 'www.example.com', 'method' => 'txt', 'host' => '_certum', 'value' => 'Token',
    ]], 'certum', true);

    Http::assertSent(fn (Request $request): bool => $request->data() === ['domain' => '_certum.example.com', 'type' => 'TXT']);
    expect($result['code'])->toBe($code);
})->with([
    ['Token', 1],
    ['token', 0],
]);

test('Certum 自动检测本地查根域 CNAME，保留目标大小写与尾点兼容', function () {
    setDnsToolsUrls([]);
    $resolver = Mockery::mock(DnsResolver::class);
    $resolver->shouldReceive('queryRecords')->once()->with('_certum.example.com', 'CNAME')->andReturn([['name' => '_certum.example.com.', 'type' => 'CNAME', 'value' => 'Token.CERTUM.PL.']]);
    app()->instance(DnsResolver::class, $resolver);

    $result = VerifyUtil::verifyValidation([[
        'domain' => '*.api.example.com', 'method' => 'cname', 'host' => '_certum.example.com.', 'value' => 'token.certum.pl',
    ]], 'certum');

    expect($result['code'])->toBe(1);
});

test('各 CA 单域名和多域名产品按统一规则查询 DNS 主机', function (string $ca, bool $single, string $domain, string $method, string $host, string $expectedOwner) {
    setDnsToolsUrls([]);
    $resolver = Mockery::mock(DnsResolver::class);
    $type = strtoupper($method);
    $token = $type === 'TXT' ? 'Token' : 'target.example.net';
    $resolver->shouldReceive('queryRecords')->once()->with($expectedOwner, $type)
        ->andReturn([['name' => $expectedOwner, 'type' => $type, 'value' => $token]]);
    app()->instance(DnsResolver::class, $resolver);
    $result = VerifyUtil::verifyValidation([compact('domain', 'method', 'host') + ['value' => $token]], $ca, $single);
    expect($result['code'])->toBe(1);
})->with([
    ['sectigo', true, 'www.example.com', 'txt', '_pki-validation.www', '_pki-validation.example.com'],
    ['sectigo', true, 'www.example.com', 'cname', '_hash.www.example.com.', '_hash.example.com'],
    ['sectigo', true, 'shop.example.com', 'cname', '_hash.shop.example.com.', '_hash.example.com'],
    ['sectigo', true, 'app.example.com', 'txt', '_pki-validation', '_pki-validation.example.com'],
    ['sectigo', true, '*.www.example.com', 'txt', '_pki-validation', '_pki-validation.example.com'],
    ['sectigo', false, 'www.example.com', 'cname', '_hash', '_hash.example.com'],
    ['digicert', false, 'api.example.co.uk', 'txt', '_dnsauth.api', '_dnsauth.example.co.uk'],
    ['unknown', false, 'api.example.com', 'cname', '_hash.api', '_hash.example.com'],
    ['unknown', false, 'www.a.api.example.co.uk', 'cname', '_hash.www.a.api.example.co.uk.', '_hash.example.co.uk'],
    ['sectigo', true, 'a.b.api.example.com', 'txt', '_pki-validation.a.b.api', '_pki-validation.example.com'],
    ['globalsign', true, 'a.api.example.com', 'txt', '_dnsauth', '_dnsauth.example.com'],
    ['digicert', false, '*.deep.api.example.co.uk', 'txt', '_dnsauth.api', '_dnsauth.example.co.uk'],
    ['certum', true, 'www.example.com', 'txt', '_certum.www', '_certum.example.com'],
    ['certum', true, 'api.example.com', 'txt', '_certum.api', '_certum.example.com'],
    ['certum', true, '*.www.example.com', 'txt', '_certum.www', '_certum.example.com'],
    ['certum', false, 'www.example.com', 'txt', '_certum', '_certum.example.com'],
    ['certum', true, 'www.example.com', 'cname', '_certum', '_certum.example.com'],
]);

test('单域 Certum 逐域快照仍是旧 CNAME 时等待同步到订单选择的 TXT', function () {
    setDnsToolsUrls([]);
    $resolver = Mockery::mock(DnsResolver::class);
    $resolver->shouldNotReceive('queryRecords');
    app()->instance(DnsResolver::class, $resolver);
    $stale = [['domain' => 'example.com', 'method' => 'cname', 'host' => '_certum', 'value' => 'old.target.test']];

    expect(VerifyUtil::verifyValidation($stale, 'certum', true, ['method' => 'txt'], 'example.com'))
        ->toMatchArray(['code' => 0, 'sync_required' => true]);
});

test('根域和 www 共用一条委托 CNAME，仍须验证两个 TXT 值', function (bool $single, bool $both) {
    setDnsToolsUrls([]);
    $resolver = Mockery::mock(DnsResolver::class);
    $target = 'label.proxy.test';
    $owner = '_certum.example.com';
    $resolver->shouldReceive('queryRecords')->once()->with($owner, 'CNAME')
        ->andReturn([['type' => 'CNAME', 'name' => $owner, 'value' => $target]]);
    $resolver->shouldReceive('queryRecords')->once()->with($target, 'TXT')
        ->andReturn([['type' => 'TXT', 'name' => $target, 'value' => 'Token0'], ['type' => 'TXT', 'name' => $target, 'value' => $both ? 'Token1' : 'Other']]);
    app()->instance(DnsResolver::class, $resolver);
    $rows = [];
    foreach (['example.com', 'www.example.com'] as $i => $domain) {
        $rows[] = ['domain' => $domain, 'method' => 'txt', 'value' => "Token$i", 'delegation_zone' => 'example.com', 'delegation_id' => 1, 'delegation_target' => $target];
    }
    $dcv = ['method' => 'txt', 'is_delegate' => true];
    $domains = 'example.com,www.example.com';
    $stale = $rows;
    $stale[1]['delegation_zone'] = 'www.example.com';
    expect(VerifyUtil::verifyValidation([$rows[0]], 'certum', $single, $dcv, $domains)['sync_required'])->toBeTrue()
        ->and(VerifyUtil::verifyValidation($stale, 'certum', $single, $dcv, $domains)['sync_required'])->toBeTrue()
        ->and(VerifyUtil::verifyValidation($rows, 'certum', $single, $dcv, $domains)['code'])->toBe((int) $both);
})->with([true, false])->with([true, false]);

test('仅根域 SAN 忽略旧的 www 独立委托', function () {
    setDnsToolsUrls([]);
    $resolver = Mockery::mock(DnsResolver::class);
    $resolver->shouldReceive('queryRecords')->once()->with('_certum.example.com', 'CNAME')
        ->andReturn([['type' => 'CNAME', 'value' => 'root.proxy.test']]);
    $resolver->shouldReceive('queryRecords')->once()->with('root.proxy.test', 'TXT')
        ->andReturn([['type' => 'TXT', 'name' => 'root.proxy.test', 'value' => 'RootToken']]);
    app()->instance(DnsResolver::class, $resolver);
    $rows = [
        ['domain' => 'example.com', 'value' => 'RootToken', 'delegation_zone' => 'example.com', 'delegation_id' => 1, 'delegation_target' => 'root.proxy.test'],
        ['domain' => 'www.example.com', 'value' => 'OldToken', 'delegation_zone' => 'www.example.com', 'delegation_id' => 2, 'delegation_target' => 'www.proxy.test'],
    ];
    $result = VerifyUtil::verifyValidation($rows, 'certum', true, ['method' => 'txt', 'is_delegate' => true], 'example.com');
    expect($result['code'])->toBe(1);
});

test('共用验证主机时缺少其他 SAN 的挑战不能凭根域通过', function (string $domains, bool $single) {
    setDnsToolsUrls([]);
    $result = VerifyUtil::verifyValidation([['domain' => 'example.com', 'method' => 'txt', 'host' => '_token', 'value' => 'Token']], 'sectigo', $single, [], $domains);
    expect($result)->toMatchArray(['code' => 0, 'sync_required' => true]);
})->with(['example.com,www.example.com', 'example.com,*.example.com', 'example.com,api.example.com'])->with([true, false]);

test('委托验证与委托健康探测均支持多跳 CNAME 链且防循环指向', function () {
    setDnsToolsUrls([]);
    $owner = '_pki-validation.example.com';
    $mid = 'mid.example.com';
    $target = 'label.proxy.test';

    $resolver = Mockery::mock(DnsResolver::class);
    $resolver->shouldReceive('queryRecords')->once()->with($owner, 'CNAME')->andReturn([
        ['type' => 'CNAME', 'value' => $mid.'.'],
    ]);
    $resolver->shouldReceive('queryRecords')->once()->with($mid, 'CNAME')->andReturn([
        ['type' => 'CNAME', 'value' => $target.'.'],
    ]);
    $resolver->shouldReceive('queryRecords')->once()->with($target, 'TXT')->andReturn([
        ['name' => $target, 'type' => 'TXT', 'value' => 'HopToken'],
    ]);
    $resolver->shouldReceive('queryRecords')->once()->with('_pki-validation.loop.example.com', 'CNAME')->andReturn([
        ['type' => 'CNAME', 'value' => 'loop-b.example.com.'],
    ]);
    $resolver->shouldReceive('queryRecords')->once()->with('loop-b.example.com', 'CNAME')->andReturn([
        ['type' => 'CNAME', 'value' => '_pki-validation.loop.example.com.'],
    ]);
    $resolver->shouldReceive('cnameRecords')->once()->with($owner)->andReturn([$mid.'.']);
    $resolver->shouldReceive('cnameRecords')->once()->with($mid)->andReturn([$target.'.']);
    $resolver->shouldReceive('cnameRecords')->once()->with('_pki-validation.loop.example.com')->andReturn(['loop-b.example.com.']);
    $resolver->shouldReceive('cnameRecords')->once()->with('loop-b.example.com')->andReturn(['_pki-validation.loop.example.com.']);
    app()->instance(DnsResolver::class, $resolver);

    $validation = [[
        'domain' => 'example.com',
        'method' => 'txt',
        'value' => 'HopToken',
        'delegation_zone' => 'example.com',
        'delegation_id' => 1,
        'delegation_target' => $target,
    ]];
    $loopValidation = [[
        'domain' => 'loop.example.com',
        'method' => 'txt',
        'value' => 'HopToken',
        'delegation_zone' => 'loop.example.com',
        'delegation_id' => 2,
        'delegation_target' => $target,
    ]];
    expect(VerifyUtil::verifyValidation($validation, 'sectigo', true, ['method' => 'txt', 'is_delegate' => true], 'example.com')['code'])->toBe(1)
        ->and(VerifyUtil::verifyValidation($loopValidation, 'sectigo', true, ['method' => 'txt', 'is_delegate' => true], 'loop.example.com')['code'])->toBe(0)
        ->and(VerifyUtil::verifyCnameDelegationDetailed($owner, $target))->toBe(['matched' => true, 'authoritative' => true])
        ->and(VerifyUtil::verifyCnameDelegationDetailed('_pki-validation.loop.example.com', $target))->toBe(['matched' => false, 'authoritative' => true]);
});

test('多跳 CNAME 链在中间跳超时或不可达时返回非权威结果且标记 dns_tools_down，不误判为配置错误', function () {
    setDnsToolsUrls(['https://dnstool1.test']);
    Http::preventStrayRequests();
    $owner = '_pki-validation.example.com';
    $mid = 'mid.cdn.example.net';
    $target = 'label.proxy.test';

    Http::fake([
        'https://dnstool1.test/api/dns/query' => function (Request $req) use ($owner, $mid) {
            if ($req['domain'] === $owner && $req['type'] === 'CNAME') {
                return Http::response(['code' => 1, 'data' => ['records' => [['name' => $owner, 'type' => 'CNAME', 'value' => $mid]]]]);
            }
            throw new ConnectionException('hop 1 timeout');
        },
    ]);

    $resolver = Mockery::mock(DnsResolver::class);
    $resolver->shouldReceive('cnameRecords')->once()->with($owner)->andReturn([$mid.'.']);
    $resolver->shouldReceive('cnameRecords')->once()->with($mid)->andReturn(null);
    $resolver->shouldReceive('queryRecords')->once()->with($owner, 'CNAME')->andReturn([['type' => 'CNAME', 'value' => $mid.'.']]);
    $resolver->shouldReceive('queryRecords')->once()->with($mid, 'CNAME')->andReturn(null);
    app()->instance(DnsResolver::class, $resolver);

    // Guzzle Client in verifyCnameDelegationDetailed hits dnstool1.test (unresolvable in container -> ConnectException -> null),
    // then local resolver returns hop 0 = [$mid] and hop 1 = null -> must return authoritative=false (unreachable)!
    expect(VerifyUtil::verifyCnameDelegationDetailed($owner, $target))
        ->toBe(['matched' => false, 'authoritative' => false]);

    $validation = [[
        'domain' => 'example.com',
        'method' => 'txt',
        'value' => 'HopToken',
        'delegation_zone' => 'example.com',
        'delegation_id' => 1,
        'delegation_target' => $target,
    ]];
    $dcvResult = VerifyUtil::verifyValidation($validation, 'sectigo', true, ['method' => 'txt', 'is_delegate' => true], 'example.com');
    expect($dcvResult['code'])->toBe(0)
        ->and($dcvResult['dns_tools_down'] ?? false)->toBeTrue();
});

test('直接验证仅为唯一 SAN 接受通配符别名', function (string $method) {
    setDnsToolsUrls([]);
    $type = strtoupper($method);
    $resolver = Mockery::mock(DnsResolver::class);
    $resolver->shouldReceive('queryRecords')->once()->with('_token.example.com', $type)
        ->andReturn([['name' => '_token.example.com', 'type' => $type, 'value' => 'target.test']]);
    app()->instance(DnsResolver::class, $resolver);
    $rows = [['domain' => 'API.example.com.', 'method' => $method, 'host' => '_token.api', 'value' => 'target.test']];
    expect(VerifyUtil::verifyValidation($rows, 'digicert', false, [], '*.api.example.com')['code'])->toBe(1)
        ->and(VerifyUtil::verifyValidation($rows, 'digicert', false, [], '*.api.example.com,api.example.com')['code'])->toBe(0);
})->with(['txt', 'cname']);
