<?php

use App\Exceptions\ApiResponseException;
use App\Jobs\CleanupDelegationTxtJob;
use App\Models\Setting;
use App\Models\SettingGroup;
use App\Services\Delegation\AutoDcvTxtService;
use App\Services\Delegation\DelegationConfigService;
use App\Services\Delegation\DelegationDnsService;
use App\Services\Order\Action;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;
use Tests\Traits\CreatesTestData;

uses(TestCase::class, CreatesTestData::class, RefreshDatabase::class)->group('database');

beforeEach(function () {
    $this->seed = true;
    $this->seeder = DatabaseSeeder::class;
    $this->service = new AutoDcvTxtService;
});

function configureAutoDcvProxyDomain(string $domain): void
{
    $config = app(DelegationConfigService::class);
    $domain = $config->normalizeDomain($domain);
    $group = SettingGroup::firstOrCreate(
        ['name' => 'delegation'],
        ['title' => '域名委托', 'weight' => 1],
    );
    Setting::updateOrCreate(
        ['group_id' => $group->id, 'key' => $config->keyForDomain($domain)],
        [
            'type' => 'array',
            'value' => [
                'domain' => $domain,
                'provider' => 'cloudflare',
                'apiToken' => 'test-token',
                'zoneId' => 'test-zone',
            ],
            'description' => '测试委托配置',
            'weight' => 2,
        ],
    );
}

// ==================== handleOrder ====================

test('handle order returns false when dcv method not txt', function () {
    $user = $this->createTestUser();
    $product = $this->createTestProduct();
    $order = $this->createTestOrder($user, $product);
    $this->createTestCert($order, [
        'dcv' => ['method' => 'http', 'dns' => ['host' => '_dnsauth']],
    ]);

    $order->refresh();
    $result = $this->service->handleOrder($order);

    expect($result)->toBeFalse();
});

test('handle order returns false when validation empty', function () {
    $user = $this->createTestUser();
    $product = $this->createTestProduct();
    $order = $this->createTestOrder($user, $product);
    $this->createTestCert($order, [
        'dcv' => ['method' => 'txt', 'dns' => ['host' => '_dnsauth']],
        'validation' => [],
    ]);

    $order->refresh();
    $result = $this->service->handleOrder($order);

    expect($result)->toBeFalse();
});

test('handle order returns true when all required records are processed', function (array $extra) {
    $user = $this->createTestUser();
    $delegation = $this->createTestDelegation($user);
    $product = $this->createTestProduct();
    $order = $this->createTestOrder($user, $product);
    $this->createTestCert($order, [
        'alternative_names' => 'example.com',
        'dcv' => ['method' => 'txt', 'is_delegate' => true, 'dns' => ['host' => '_dnsauth']],
        'validation' => [
            [
                'host' => '_dnsauth.example.com',
                'domain' => 'example.com',
                'value' => 'token123',
                'auto_txt_written' => true,
                'delegation_id' => $delegation->id,
            ],
            ...$extra,
        ],
    ]);

    $order->refresh();
    $result = $this->service->handleOrder($order);

    expect($result)->toBeTrue();
})->with([
    '仅必需记录' => [[]],
    '保留无关记录' => [[['domain' => 'outside.example.com', 'method' => 'txt', 'is_delegate' => false]]],
]);

test('handle order routes each delegation write through its bound proxy domain', function () {
    $user = $this->createTestUser();
    $product = $this->createTestProduct();
    $order = $this->createTestOrder($user, $product);
    $legacyDelegation = $this->createTestDelegation($user, [
        'zone' => 'legacy.example.com',
        'proxy_domain' => 'legacy-proxy.example.com',
    ]);
    $cloudDelegation = $this->createTestDelegation($user, [
        'zone' => 'cloud.example.com',
        'proxy_domain' => 'cloud-proxy.example.com',
    ]);
    $this->createTestCert($order, [
        'dcv' => ['method' => 'txt', 'is_delegate' => true, 'dns' => ['host' => '_dnsauth']],
        'validation' => [
            ['host' => '_dnsauth.legacy.example.com', 'domain' => 'legacy.example.com', 'value' => 'LEGACY-TOKEN'],
            ['host' => '_dnsauth.cloud.example.com', 'domain' => 'cloud.example.com', 'value' => 'CLOUD-TOKEN'],
        ],
    ]);

    $dns = Mockery::mock(DelegationDnsService::class);
    $dns->shouldReceive('setTxtByLabel')
        ->once()
        ->with('legacy-proxy.example.com', $legacyDelegation->label, ['LEGACY-TOKEN'])
        ->andReturnTrue();
    $dns->shouldReceive('setTxtByLabel')
        ->once()
        ->with('cloud-proxy.example.com', $cloudDelegation->label, ['CLOUD-TOKEN'])
        ->andReturnTrue();
    $property = new ReflectionProperty($this->service, 'dnsService');
    $property->setValue($this->service, $dns);

    expect($this->service->handleOrder($order->fresh()))->toBeTrue();
    expect($order->latestCert()->first()->validation)
        ->each->toHaveKey('auto_txt_written', true);
});

test('同步更换 Certum owner 时委托写入任务不覆盖新的验证记录', function () {
    $user = $this->createTestUser();
    $product = $this->createTestProduct(['ca' => 'certum']);
    $order = $this->createTestOrder($user, $product);
    $delegation = $this->createTestDelegation($user, ['zone' => 'api.example.com', 'prefix' => '_certum']);
    $cert = $this->createTestCert($order, [
        'dcv' => ['method' => 'txt', 'ca' => 'certum', 'is_delegate' => true],
        'validation' => [[
            'domain' => 'api.example.com', 'host' => '_certum.api', 'value' => 'OldToken', 'method' => 'txt',
            'delegation_id' => $delegation->id,
        ]],
    ]);
    $fresh = [[
        'domain' => 'api.example.com', 'host' => '_certum.example.com', 'value' => 'NewToken', 'method' => 'txt',
        'is_delegate' => false,
    ]];
    $dns = Mockery::mock(DelegationDnsService::class);
    $dns->shouldReceive('setTxtByLabel')->once()->with($delegation->proxy_domain, $delegation->label, ['OldToken'])
        ->andReturnUsing(function () use ($cert, $fresh) {
            $cert->update(['validation' => $fresh]);

            return true;
        });
    $property = new ReflectionProperty($this->service, 'dnsService');
    $property->setValue($this->service, $dns);

    expect($this->service->handleOrder($order->fresh()))->toBeFalse()
        ->and($cert->fresh()->validation)->toBe($fresh)
        ->and($this->service->shouldProcessDelegation($order->fresh()))->toBeFalse();
});

test('多域名旧订单写入前纠正跨域绑定，已有写入标记也需重写', function () {
    $user = $this->createTestUser();
    $product = $this->createTestProduct(['ca' => 'digicert']);
    $order = $this->createTestOrder($user, $product);
    $persisted = $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'proxy_domain' => 'persisted-proxy.example.com',
    ]);
    $exact = $this->createTestDelegation($user, [
        'zone' => 'sub.example.com',
        'proxy_domain' => 'rematched-proxy.example.com',
    ]);
    $this->createTestCert($order, [
        'dcv' => ['method' => 'txt', 'is_delegate' => true, 'ca' => 'digicert', 'dns' => ['host' => '_dnsauth']],
        'validation' => [[
            'host' => '_dnsauth.sub.example.com',
            'domain' => 'sub.example.com',
            'value' => 'PERSISTED-TOKEN',
            'delegation_id' => $persisted->id,
            'auto_txt_written' => true,
        ]],
    ]);

    $dns = Mockery::mock(DelegationDnsService::class);
    $dns->shouldReceive('setTxtByLabel')
        ->once()
        ->with('rematched-proxy.example.com', $exact->label, ['PERSISTED-TOKEN'])
        ->andReturnTrue();
    $property = new ReflectionProperty($this->service, 'dnsService');
    $property->setValue($this->service, $dns);

    expect($this->service->handleOrder($order->fresh()))->toBeTrue();
});

test('validation target writes txt to the frozen domain without switching the shared delegation', function () {
    configureAutoDcvProxyDomain('new.example.net');

    $user = $this->createTestUser();
    $product = $this->createTestProduct(['ca' => 'digicert']);
    $order = $this->createTestOrder($user, $product);
    $delegation = $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'prefix' => '_dnsauth',
        'proxy_domain' => 'old.example.com',
        'valid' => true,
    ]);
    $this->createTestCert($order, [
        'dcv' => ['method' => 'txt', 'is_delegate' => true, 'ca' => 'digicert', 'dns' => ['host' => '_dnsauth']],
        'validation' => [[
            'host' => '_dnsauth.example.com',
            'domain' => 'example.com',
            'value' => 'PENDING-TOKEN',
            'delegation_id' => $delegation->id,
            'delegation_target' => $delegation->label.'.new.example.net',
        ]],
    ]);

    $dns = Mockery::mock(DelegationDnsService::class);
    $dns->shouldReceive('setTxtByLabel')
        ->once()
        ->with('new.example.net', $delegation->label, ['PENDING-TOKEN'])
        ->andReturnTrue();
    $property = new ReflectionProperty($this->service, 'dnsService');
    $property->setValue($this->service, $dns);

    expect($this->service->handleOrder($order->fresh()))->toBeTrue();

    $validation = $order->latestCert()->firstOrFail()->validation;
    expect($delegation->fresh()->proxy_domain)->toBe('old.example.com')
        ->and($validation[0]['delegation_target'])->toBe($delegation->label.'.new.example.net')
        ->and($validation[0]['auto_txt_written'])->toBeTrue();
});

// ==================== allTxtRecordsProcessed ====================

test('all txt records processed', function (array $validation, bool $expected) {
    $result = $this->service->allTxtRecordsProcessed($validation);
    expect($result)->toBe($expected);
})->with([
    '空数组' => [[], true],
    '全部已处理' => [
        [
            ['auto_txt_written' => true],
            ['auto_txt_written' => true],
        ],
        true,
    ],
    '部分已处理' => [
        [
            ['auto_txt_written' => true],
            ['auto_txt_written' => false],
        ],
        false,
    ],
    '无标记' => [
        [
            ['host' => 'example.com'],
        ],
        false,
    ],
    '标记为false' => [
        [
            ['auto_txt_written' => false],
        ],
        false,
    ],
]);

// ==================== splitPrefixAndZone ====================

test('split prefix and zone', function (string $host, ?string $expectedPrefix, ?string $expectedZone) {
    $reflection = new ReflectionClass($this->service);
    $method = $reflection->getMethod('splitPrefixAndZone');

    [$prefix, $zone] = $method->invoke($this->service, $host);

    expect($prefix)->toBe($expectedPrefix);
    expect($zone)->toBe($expectedZone);
})->with([
    '_dnsauth' => ['_dnsauth.example.com', '_dnsauth', 'example.com'],
    '_pki-validation' => ['_pki-validation.example.com', '_pki-validation', 'example.com'],
    '_certum' => ['_certum.example.com', '_certum', 'example.com'],
    '子域名' => ['_dnsauth.sub.example.com', '_dnsauth', 'sub.example.com'],
    '多级子域名' => ['_dnsauth.a.b.example.com', '_dnsauth', 'a.b.example.com'],
    '不支持的前缀' => ['_unknown.example.com', null, null],
    '_acme-challenge不再支持' => ['_acme-challenge.example.com', null, null],
    '太短' => ['_dnsauth.com', null, null],
    '无前缀' => ['example.com', null, null],
    '大写转换' => ['_DNSAUTH.EXAMPLE.COM', '_dnsauth', 'example.com'],
]);

// ==================== shouldProcessDelegation ====================

test('should process delegation returns false when no changes', function () {
    $user = $this->createTestUser();
    $product = $this->createTestProduct();
    $order = $this->createTestOrder($user, $product);
    $this->createTestCert($order, [
        'dcv' => ['method' => 'txt', 'dns' => ['host' => '_dnsauth']],
        'validation' => [
            [
                'host' => '_dnsauth.example.com',
                'domain' => 'example.com',
                'value' => 'token123',
                'auto_txt_written' => true,
            ],
        ],
    ]);

    $order->refresh();
    $result = $this->service->shouldProcessDelegation($order);

    expect($result)->toBeFalse();
});

test('should process delegation returns true when has changes', function () {
    $user = $this->createTestUser();
    $product = $this->createTestProduct();
    $order = $this->createTestOrder($user, $product);

    // 创建委托记录
    $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'prefix' => '_dnsauth',
        'valid' => true,
    ]);

    $this->createTestCert($order, [
        'dcv' => ['method' => 'txt', 'dns' => ['host' => '_dnsauth']],
        'validation' => [
            [
                'host' => '_dnsauth.example.com',
                'domain' => 'example.com',
                'value' => 'token123',
            ],
        ],
    ]);

    $order->refresh();
    $result = $this->service->shouldProcessDelegation($order);

    expect($result)->toBeTrue();
});

// ==================== collectTxtRecords ====================

test('collect txt records skips already processed', function () {
    $user = $this->createTestUser();
    $product = $this->createTestProduct();
    $order = $this->createTestOrder($user, $product);
    $this->createTestCert($order, [
        'dcv' => ['method' => 'txt', 'dns' => ['host' => '_dnsauth']],
        'validation' => [
            [
                'host' => '_dnsauth.example.com',
                'domain' => 'example.com',
                'value' => 'token123',
                'auto_txt_written' => true,
            ],
        ],
    ]);

    $reflection = new ReflectionClass($this->service);
    $method = $reflection->getMethod('collectTxtRecords');

    $order->refresh();
    [$txtRecords, $updatedValidation, $hasChanges] = $method->invoke($this->service, $order);

    expect($txtRecords)->toBeEmpty();
    expect($hasChanges)->toBeFalse();
});

test('collect txt records skips incomplete validation', function () {
    $user = $this->createTestUser();
    $product = $this->createTestProduct();
    $order = $this->createTestOrder($user, $product);
    $this->createTestCert($order, [
        'dcv' => ['method' => 'txt', 'dns' => ['host' => '_dnsauth']],
        'validation' => [
            [
                'host' => '_dnsauth.example.com',
                // 缺少 domain 和 value
            ],
        ],
    ]);

    $reflection = new ReflectionClass($this->service);
    $method = $reflection->getMethod('collectTxtRecords');

    $order->refresh();
    [$txtRecords, $updatedValidation, $hasChanges] = $method->invoke($this->service, $order);

    expect($txtRecords)->toBeEmpty();
    expect($hasChanges)->toBeFalse();
});

test('collect txt records uses dcv host when validation host missing', function () {
    $user = $this->createTestUser();
    $product = $this->createTestProduct();
    $order = $this->createTestOrder($user, $product);

    // 创建委托记录
    $delegation = $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'prefix' => '_dnsauth',
        'valid' => true,
    ]);

    $this->createTestCert($order, [
        'dcv' => ['method' => 'txt', 'dns' => ['host' => '_dnsauth']],
        'validation' => [
            [
                // host 缺失，依赖 dcv.dns.host 回退
                'domain' => 'example.com',
                'value' => 'token123',
            ],
        ],
    ]);

    $reflection = new ReflectionClass($this->service);
    $method = $reflection->getMethod('collectTxtRecords');

    $order->refresh();
    [$txtRecords, $updatedValidation, $hasChanges] = $method->invoke($this->service, $order);

    expect($txtRecords)->toHaveCount(1);
    expect($updatedValidation[0]['delegation_id'])->toBe($delegation->id);
    expect($updatedValidation[0]['auto_txt_written'])->toBeTrue();
    expect($hasChanges)->toBeTrue();
});

test('collect txt records expands prefix only host', function () {
    $user = $this->createTestUser();
    $product = $this->createTestProduct();
    $order = $this->createTestOrder($user, $product);

    // 创建委托记录
    $delegation = $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'prefix' => '_dnsauth',
        'valid' => true,
    ]);

    $this->createTestCert($order, [
        'dcv' => ['method' => 'txt', 'dns' => ['host' => '_dnsauth']],
        'validation' => [
            [
                // 仅前缀，需补全域名
                'host' => '_dnsauth',
                'domain' => 'example.com',
                'value' => 'token123',
            ],
        ],
    ]);

    $reflection = new ReflectionClass($this->service);
    $method = $reflection->getMethod('collectTxtRecords');

    $order->refresh();
    [$txtRecords, $updatedValidation, $hasChanges] = $method->invoke($this->service, $order);

    expect($txtRecords)->toHaveCount(1);
    expect($updatedValidation[0]['delegation_id'])->toBe($delegation->id);
    expect($updatedValidation[0]['auto_txt_written'])->toBeTrue();
    expect($hasChanges)->toBeTrue();
});

test('collect txt records skips when missing host and dcv host', function () {
    $user = $this->createTestUser();
    $product = $this->createTestProduct();
    $order = $this->createTestOrder($user, $product);

    $this->createTestCert($order, [
        'dcv' => ['method' => 'txt'],
        'validation' => [
            [
                'domain' => 'example.com',
                'value' => 'token123',
            ],
        ],
    ]);

    $reflection = new ReflectionClass($this->service);
    $method = $reflection->getMethod('collectTxtRecords');

    $order->refresh();
    [$txtRecords, $updatedValidation, $hasChanges] = $method->invoke($this->service, $order);

    expect($txtRecords)->toBeEmpty();
    expect($hasChanges)->toBeFalse();
    expect($updatedValidation[0])->not->toHaveKey('auto_txt_written');
});

test('collect txt records groups by delegation and frozen target', function () {
    $user = $this->createTestUser();
    $product = $this->createTestProduct();
    $order = $this->createTestOrder($user, $product);

    // 创建委托记录
    $delegation = $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'prefix' => '_dnsauth',
        'valid' => true,
    ]);

    $this->createTestCert($order, [
        'dcv' => ['method' => 'txt', 'dns' => ['host' => '_dnsauth']],
        'validation' => [
            [
                'host' => '_dnsauth.example.com',
                'domain' => 'example.com',
                'value' => 'token1',
            ],
            [
                'host' => '_dnsauth.example.com',
                'domain' => 'example.com',
                'value' => 'token2',
            ],
        ],
    ]);

    $reflection = new ReflectionClass($this->service);
    $method = $reflection->getMethod('collectTxtRecords');

    $order->refresh();
    [$txtRecords, $updatedValidation, $hasChanges] = $method->invoke($this->service, $order);

    expect($txtRecords)->toHaveCount(1);
    expect(array_values($txtRecords)[0]['tokens'])->toHaveCount(2);
    expect($hasChanges)->toBeTrue();
});

test('handle order separates the same delegation tokens by frozen target', function () {
    configureAutoDcvProxyDomain('old.example.net');
    configureAutoDcvProxyDomain('new.example.net');

    $user = $this->createTestUser();
    $product = $this->createTestProduct(['ca' => 'digicert']);
    $order = $this->createTestOrder($user, $product);
    $delegation = $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'prefix' => '_dnsauth',
        'proxy_domain' => 'old.example.net',
    ]);
    $this->createTestCert($order, [
        'dcv' => ['method' => 'txt', 'is_delegate' => true, 'ca' => 'digicert'],
        'validation' => [
            [
                'host' => '_dnsauth.example.com',
                'domain' => 'example.com',
                'value' => 'OLD-TOKEN',
                'delegation_id' => $delegation->id,
                'delegation_target' => $delegation->label.'.old.example.net',
            ],
            [
                'host' => '_dnsauth.example.com',
                'domain' => 'example.com',
                'value' => 'NEW-TOKEN',
                'delegation_id' => $delegation->id,
                'delegation_target' => $delegation->label.'.new.example.net',
            ],
        ],
    ]);

    $dns = Mockery::mock(DelegationDnsService::class);
    $dns->shouldReceive('setTxtByLabel')
        ->once()
        ->with('old.example.net', $delegation->label, ['OLD-TOKEN'])
        ->andReturnTrue();
    $dns->shouldReceive('setTxtByLabel')
        ->once()
        ->with('new.example.net', $delegation->label, ['NEW-TOKEN'])
        ->andReturnTrue();
    $property = new ReflectionProperty($this->service, 'dnsService');
    $property->setValue($this->service, $dns);

    expect($this->service->handleOrder($order->fresh()))->toBeTrue();
    expect($order->latestCert()->firstOrFail()->validation)
        ->each->toHaveKey('auto_txt_written', true);
});

test('collect txt records marks delegation id', function () {
    $user = $this->createTestUser();
    $product = $this->createTestProduct();
    $order = $this->createTestOrder($user, $product);

    // 创建委托记录
    $delegation = $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'prefix' => '_dnsauth',
        'valid' => true,
    ]);

    $this->createTestCert($order, [
        'dcv' => ['method' => 'txt', 'dns' => ['host' => '_dnsauth']],
        'validation' => [
            [
                'host' => '_dnsauth.example.com',
                'domain' => 'example.com',
                'value' => 'token123',
            ],
        ],
    ]);

    $reflection = new ReflectionClass($this->service);
    $method = $reflection->getMethod('collectTxtRecords');

    $order->refresh();
    [$txtRecords, $updatedValidation, $hasChanges] = $method->invoke($this->service, $order);

    expect($updatedValidation[0]['delegation_id'])->toBe($delegation->id);
    expect($updatedValidation[0]['auto_txt_written'])->toBeTrue();
    expect($updatedValidation[0]['auto_txt_written_at'])->not->toBeEmpty();
});

test('collect txt records skips when no delegation found', function () {
    $user = $this->createTestUser();
    $product = $this->createTestProduct();
    $order = $this->createTestOrder($user, $product);
    // 不创建委托记录

    $this->createTestCert($order, [
        'dcv' => ['method' => 'txt', 'dns' => ['host' => '_dnsauth']],
        'validation' => [
            [
                'host' => '_dnsauth.example.com',
                'domain' => 'example.com',
                'value' => 'token123',
            ],
        ],
    ]);

    $reflection = new ReflectionClass($this->service);
    $method = $reflection->getMethod('collectTxtRecords');

    $order->refresh();
    [$txtRecords, $updatedValidation, $hasChanges] = $method->invoke($this->service, $order);

    expect($txtRecords)->toBeEmpty();
    expect($hasChanges)->toBeFalse();
    expect($updatedValidation[0])->not->toHaveKey('auto_txt_written');
});

test('非 Certum 单域名 www 旧 SAN 主机按根域委托写入', function () {
    $user = $this->createTestUser();
    $product = $this->createTestProduct(['ca' => 'sectigo', 'total_max' => 1]);
    $order = $this->createTestOrder($user, $product);

    // 委托记录建在根域（单域名 www 回落根域）
    $delegation = $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'prefix' => '_pki-validation',
        'valid' => true,
    ]);

    // 证书域名是直属 www，DCV host 为 www host
    $this->createTestCert($order, [
        'common_name' => 'www.example.com',
        'alternative_names' => 'www.example.com',
        'dcv' => ['method' => 'txt', 'is_delegate' => true, 'dns' => ['host' => '_pki-validation']],
        'validation' => [
            [
                'host' => '_pki-validation.www.example.com',
                'domain' => 'www.example.com',
                'value' => 'token-www',
            ],
        ],
    ]);

    $reflection = new ReflectionClass($this->service);
    $method = $reflection->getMethod('collectTxtRecords');

    $order->refresh();
    [$txtRecords, $updatedValidation, $hasChanges] = $method->invoke($this->service, $order);

    // 直属 www 回落命中根域委托
    expect($txtRecords)->toHaveCount(1);
    expect(array_values($txtRecords)[0]['delegation']->id)->toBe($delegation->id);
    expect($updatedValidation[0]['delegation_id'])->toBe($delegation->id);
    expect($updatedValidation[0]['host'])->toBe('_pki-validation');
    expect($updatedValidation[0]['auto_txt_written'])->toBeTrue();
    expect($hasChanges)->toBeTrue();
});

test('非 Certum 单域名普通子域不回落根域委托，只命中精确子域委托', function () {
    $user = $this->createTestUser();
    $product = $this->createTestProduct(['ca' => 'sectigo', 'total_max' => 1]);
    $order = $this->createTestOrder($user, $product);

    $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'prefix' => '_pki-validation',
        'valid' => true,
    ]);

    $this->createTestCert($order, [
        'common_name' => 'sub.example.com',
        'alternative_names' => 'sub.example.com',
        'dcv' => ['method' => 'txt', 'is_delegate' => true, 'dns' => ['host' => '_pki-validation']],
        'validation' => [
            [
                'host' => '_pki-validation.sub.example.com',
                'domain' => 'sub.example.com',
                'value' => 'token-sub',
            ],
        ],
    ]);

    $reflection = new ReflectionClass($this->service);
    $method = $reflection->getMethod('collectTxtRecords');

    $order->refresh();
    [$txtRecords, $updatedValidation, $hasChanges] = $method->invoke($this->service, $order);

    expect($txtRecords)->toBeEmpty()
        ->and($hasChanges)->toBeFalse()
        ->and($updatedValidation[0])->not->toHaveKey('delegation_id');

    $subDelegation = $this->createTestDelegation($user, [
        'zone' => 'sub.example.com',
        'prefix' => '_pki-validation',
        'valid' => true,
    ]);

    [$txtRecords, $updatedValidation, $hasChanges] = $method->invoke($this->service, $order->fresh());

    expect($txtRecords)->toHaveCount(1)
        ->and(array_values($txtRecords)[0]['delegation']->id)->toBe($subDelegation->id)
        ->and($updatedValidation[0]['delegation_id'])->toBe($subDelegation->id)
        ->and($updatedValidation[0]['delegation_zone'])->toBe('sub.example.com')
        ->and($updatedValidation[0]['host'])->toBe('_pki-validation.sub')
        ->and($updatedValidation[0]['auto_txt_written'])->toBeTrue()
        ->and($hasChanges)->toBeTrue();
});

test('Certum 子域不能使用根域委托记录', function () {
    $user = $this->createTestUser();
    $product = $this->createTestProduct(['ca' => 'certum']);
    $order = $this->createTestOrder($user, $product);

    $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'prefix' => '_certum',
        'valid' => true,
    ]);

    $this->createTestCert($order, [
        'common_name' => 'sub.example.com',
        'alternative_names' => 'sub.example.com',
        'dcv' => ['method' => 'txt', 'is_delegate' => true, 'dns' => ['host' => '_certum']],
        'validation' => [
            [
                'host' => '_certum.sub.example.com',
                'domain' => 'sub.example.com',
                'value' => 'token-certum',
            ],
        ],
    ]);

    $reflection = new ReflectionClass($this->service);
    $method = $reflection->getMethod('collectTxtRecords');

    $order->refresh();
    [$txtRecords, $updatedValidation, $hasChanges] = $method->invoke($this->service, $order);

    expect($txtRecords)->toBeEmpty();
    expect($updatedValidation[0])->not->toHaveKey('delegation_id');
    expect($hasChanges)->toBeFalse();
});

// 根域证书也能命中（不回落也对，回归保护）
test('collect txt records matches root delegation for root domain (sectigo)', function () {
    $user = $this->createTestUser();
    $product = $this->createTestProduct(['ca' => 'sectigo']);
    $order = $this->createTestOrder($user, $product);

    $delegation = $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'prefix' => '_pki-validation',
        'valid' => true,
    ]);

    $this->createTestCert($order, [
        'common_name' => 'example.com',
        'alternative_names' => 'example.com',
        'dcv' => ['method' => 'txt', 'is_delegate' => true, 'dns' => ['host' => '_pki-validation']],
        'validation' => [
            [
                'host' => '_pki-validation.example.com',
                'domain' => 'example.com',
                'value' => 'token-root',
            ],
        ],
    ]);

    $reflection = new ReflectionClass($this->service);
    $method = $reflection->getMethod('collectTxtRecords');

    $order->refresh();
    [$txtRecords, $updatedValidation, $hasChanges] = $method->invoke($this->service, $order);

    expect($txtRecords)->toHaveCount(1);
    expect($updatedValidation[0]['delegation_id'])->toBe($delegation->id);
    expect($hasChanges)->toBeTrue();
});

test('多域名 DigiCert 子域不能使用根域委托', function () {
    $user = $this->createTestUser();
    $product = $this->createTestProduct(['ca' => 'digicert']);
    $order = $this->createTestOrder($user, $product);

    // 委托建在根域，但 exact CA 不回落
    $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'prefix' => '_dnsauth',
        'valid' => true,
    ]);

    $this->createTestCert($order, [
        'common_name' => 'sub.example.com',
        'alternative_names' => 'sub.example.com',
        'dcv' => ['method' => 'txt', 'is_delegate' => true, 'dns' => ['host' => '_dnsauth']],
        'validation' => [
            [
                'host' => '_dnsauth.sub.example.com',
                'domain' => 'sub.example.com',
                'value' => 'token-exact',
            ],
        ],
    ]);

    $reflection = new ReflectionClass($this->service);
    $method = $reflection->getMethod('collectTxtRecords');

    $order->refresh();
    [$txtRecords, $updatedValidation, $hasChanges] = $method->invoke($this->service, $order);

    // exact CA 子域不回落根域委托 → 未命中
    expect($txtRecords)->toBeEmpty();
    expect($hasChanges)->toBeFalse();
    expect($updatedValidation[0])->not->toHaveKey('auto_txt_written');
});

// ==================== 232：ca 取值源对齐 dcv['ca']（防订单创建后 product.ca 改指 miss）====================

// 核心防回归：product 订单创建后被改指 sectigo，但委托按创建期 dcv['ca']=certum 建（_certum）。
// 旧代码用实时 product->ca=sectigo → _pki-validation prefix → 查不到 → 静默 miss、TXT 不写；
// 修复后用 dcv['ca']=certum → _certum → 命中。
test('232 dcv[ca] 优先 product->ca：product 改指别家 CA 仍按 dcv[ca] 命中', function () {
    $user = $this->createTestUser();
    $product = $this->createTestProduct(['ca' => 'sectigo']); // 订单创建后改指
    $order = $this->createTestOrder($user, $product);

    // 委托按创建期 dcv['ca']=certum 建（_certum prefix）
    $delegation = $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'prefix' => '_certum',
        'valid' => true,
    ]);

    $this->createTestCert($order, [
        'common_name' => 'example.com',
        'alternative_names' => 'example.com',
        'dcv' => ['method' => 'txt', 'is_delegate' => true, 'ca' => 'certum', 'dns' => ['host' => '_certum']],
        'validation' => [
            ['host' => '_certum.example.com', 'domain' => 'example.com', 'value' => 'tok'],
        ],
    ]);

    $reflection = new ReflectionClass($this->service);
    $method = $reflection->getMethod('collectTxtRecords');
    $order->refresh();
    [$txtRecords, $updatedValidation, $hasChanges] = $method->invoke($this->service, $order);

    // dcv['ca']=certum → _certum → 命中（若用 product->ca=sectigo → _pki-validation → miss）
    expect($txtRecords)->toHaveCount(1);
    expect($updatedValidation[0]['delegation_id'])->toBe($delegation->id);
    expect($hasChanges)->toBeTrue();
});

// dcv['ca'] 缺失（legacy 订单）时回落 product->ca，保持兼容
test('232 dcv[ca] 缺失时回落 product->ca（legacy 订单兼容）', function () {
    $user = $this->createTestUser();
    $product = $this->createTestProduct(['ca' => 'certum']);
    $order = $this->createTestOrder($user, $product);
    $delegation = $this->createTestDelegation($user, ['zone' => 'example.com', 'prefix' => '_certum', 'valid' => true]);

    $this->createTestCert($order, [
        'common_name' => 'example.com',
        'alternative_names' => 'example.com',
        // dcv 无 'ca' → 回落 product->ca=certum
        'dcv' => ['method' => 'txt', 'is_delegate' => true, 'dns' => ['host' => '_certum']],
        'validation' => [
            ['host' => '_certum.example.com', 'domain' => 'example.com', 'value' => 'tok'],
        ],
    ]);

    $reflection = new ReflectionClass($this->service);
    $method = $reflection->getMethod('collectTxtRecords');
    $order->refresh();
    [$txtRecords, $updatedValidation, $hasChanges] = $method->invoke($this->service, $order);

    expect($txtRecords)->toHaveCount(1);
    expect($updatedValidation[0]['delegation_id'])->toBe($delegation->id);
    expect($hasChanges)->toBeTrue();
});

// 未命中委托 → Log::warning（含 order_id/zone 上下文），surface 静默 miss
test('232 未命中委托 → Log::warning（含 zone 上下文）', function () {
    Log::spy();

    $user = $this->createTestUser();
    $product = $this->createTestProduct(['ca' => 'certum']);
    $order = $this->createTestOrder($user, $product);
    // 不创建委托记录 → miss

    $this->createTestCert($order, [
        'common_name' => 'example.com',
        'alternative_names' => 'example.com',
        'dcv' => ['method' => 'txt', 'is_delegate' => true, 'ca' => 'certum', 'dns' => ['host' => '_certum']],
        'validation' => [
            ['host' => '_certum.example.com', 'domain' => 'example.com', 'value' => 'tok'],
        ],
    ]);

    $reflection = new ReflectionClass($this->service);
    $method = $reflection->getMethod('collectTxtRecords');
    $order->refresh();
    [$txtRecords, , $hasChanges] = $method->invoke($this->service, $order);

    expect($txtRecords)->toBeEmpty();
    expect($hasChanges)->toBeFalse();

    Log::shouldHaveReceived('warning')
        ->withArgs(function ($message, $context = []) use ($order) {
            return str_contains((string) $message, '未命中委托配置')
                && ($context['zone'] ?? null) === 'example.com'
                && ($context['order_id'] ?? null) === $order->id;
        })
        ->once();
});

test('清理原证书冻结目标的 TXT 值并保留同名其他值和委托绑定', function () {
    configureAutoDcvProxyDomain('old.example.com');
    $user = $this->createTestUser();
    $delegation = $this->createTestDelegation($user, ['proxy_domain' => 'proxy.example.com']);
    $order = $this->createTestOrder($user, $this->createTestProduct());
    $cert = $this->createTestCert($order, [
        'status' => 'active',
        'validation' => [[
            'delegation_id' => $delegation->id,
            'delegation_target' => $delegation->label.'.old.example.com',
            'value' => 'old-token',
            'auto_txt_written' => true,
            'auto_txt_written_at' => now()->toDateTimeString(),
        ]],
    ]);
    $dns = Mockery::mock(DelegationDnsService::class);
    $dns->shouldReceive('getAllTxtRecords')->twice()->with('old.example.com')->andReturn([
        ['id' => 'old-id', 'name' => $delegation->label, 'value' => 'old-token'],
        ['id' => 'new-id', 'name' => $delegation->label, 'value' => 'new-token'],
    ], [
        ['id' => 'new-id', 'name' => $delegation->label, 'value' => 'new-token'],
    ]);
    $dns->shouldReceive('deleteRecords')->once()->with('old.example.com', ['old-id']);
    $dns->shouldReceive('deleteRecords')->once()->with('old.example.com', []);
    (new ReflectionProperty($this->service, 'dnsService'))->setValue($this->service, $dns);

    $this->service->cleanupCertificate($cert);
    $this->service->cleanupCertificate($cert);

    expect($cert->fresh()->validation[0])->toMatchArray([
        'delegation_id' => $delegation->id,
        'delegation_target' => $delegation->label.'.old.example.com',
        'value' => 'old-token',
    ])->not->toHaveKeys(['auto_txt_written', 'auto_txt_written_at']);
});

test('精准清理保留其他 processing 证书引用的相同目标和值', function (string $status, bool $protected) {
    $user = $this->createTestUser();
    $delegation = $this->createTestDelegation($user);
    $validation = [['delegation_id' => $delegation->id, 'value' => 'shared-token', 'auto_txt_written' => true]];
    $cert = $this->createTestCert($this->createTestOrder($user, $this->createTestProduct()), [
        'status' => 'active', 'validation' => $validation,
    ]);
    $sibling = $this->createTestDelegation($user, ['zone' => 'www.example.com', 'label' => $delegation->label]);
    $this->createTestCert($this->createTestOrder($user, $this->createTestProduct()), [
        'status' => $status, 'validation' => [['delegation_id' => $sibling->id, 'value' => 'shared-token']],
    ]);
    $dns = Mockery::mock(DelegationDnsService::class);
    if ($protected) {
        $dns->shouldNotReceive('getAllTxtRecords');
    } else {
        $dns->shouldReceive('getAllTxtRecords')->once()->with('proxy.example.com')->andReturn([]);
        $dns->shouldReceive('deleteRecords')->once()->with('proxy.example.com', []);
    }
    (new ReflectionProperty($this->service, 'dnsService'))->setValue($this->service, $dns);
    $this->service->cleanupCertificate($cert);
    expect(isset($cert->fresh()->validation[0]['auto_txt_written']))->toBe($protected);
})->with([['processing', true], ['approving', false]]);

test('精准清理失败保留写入标记且不向同步操作抛异常', function () {
    $user = $this->createTestUser();
    $delegation = $this->createTestDelegation($user);
    $cert = $this->createTestCert($this->createTestOrder($user, $this->createTestProduct()), [
        'status' => 'cancelled',
        'validation' => [['delegation_id' => $delegation->id, 'value' => 'token', 'auto_txt_written' => true]],
    ]);
    $dns = Mockery::mock(DelegationDnsService::class);
    $dns->shouldReceive('getAllTxtRecords')->once()->andReturn([
        ['id' => 'record-id', 'name' => $delegation->label, 'value' => 'token'],
    ]);
    $dns->shouldReceive('deleteRecords')->once()->andThrow(new RuntimeException('test failure'));
    (new ReflectionProperty($this->service, 'dnsService'))->setValue($this->service, $dns);
    Log::spy();

    $this->service->cleanupCertificate($cert);

    expect($cert->fresh()->validation[0]['auto_txt_written'])->toBeTrue();
    Log::shouldHaveReceived('error')->withArgs(fn ($message) => $message === '同步后委托 TXT 清理失败')->once();
});

test('异步清理任务序列化后仍使用入队时的原证书验证快照', function () {
    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct());
    $validation = [['delegation_id' => 123, 'delegation_target' => 'label.old.example.com', 'value' => 'old-token']];
    $cert = $this->createTestCert($order, ['status' => 'cancelled', 'validation' => $validation]);
    $payload = serialize(new CleanupDelegationTxtJob($cert->id, $validation));
    $cert->update(['validation' => [['value' => 'new-token']]]);

    $service = Mockery::mock(AutoDcvTxtService::class);
    $service->shouldReceive('cleanupCertificate')->once()->withArgs(fn ($snapshot) => $snapshot->id === $cert->id
        && $snapshot->validation === $validation);
    unserialize($payload)->handle($service);
});

test('委托任务返回服务商安全错误且不标记写入成功', function () {
    $user = $this->createTestUser();
    $product = $this->createTestProduct(['ca' => 'digicert']);
    $order = $this->createTestOrder($user, $product);
    configureAutoDcvProxyDomain('proxy.example.com');
    $delegation = $this->createTestDelegation($user, ['zone' => 'example.com', 'proxy_domain' => 'proxy.example.com']);
    $cert = $this->createTestCert($order, [
        'dcv' => ['method' => 'txt', 'is_delegate' => true, 'ca' => 'digicert'],
        'validation' => [[
            'domain' => 'example.com', 'host' => '_dnsauth.example.com',
            'value' => 'test-token', 'delegation_id' => $delegation->id,
        ]],
    ]);
    Http::fake(['*' => Http::response([
        'success' => false,
        'errors' => [['code' => 10000, 'message' => 'never-expose-secret']],
    ], 403)]);

    try {
        app(Action::class)->delegation($order->id);
        test()->fail('委托任务应返回失败');
    } catch (ApiResponseException $e) {
        expect($e->getApiResponse())->toMatchArray([
            'code' => 0,
            'msg' => "订单 #{$order->id} 委托解析失败：Cloudflare DNS 查询记录：身份认证失败（10000），HTTP 403",
        ]);
    }
    expect($cert->fresh()->validation[0]['auto_txt_written'] ?? false)->toBeFalse();
});

test('旧 www 委托归并时自动写入沿用同单根域冻结目标', function () {
    configureAutoDcvProxyDomain('old.example.net');
    configureAutoDcvProxyDomain('new.example.net');
    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct(['ca' => 'certum', 'total_max' => 5]));
    $root = $this->createTestDelegation($user, ['prefix' => '_certum', 'proxy_domain' => 'new.example.net']);
    $www = $this->createTestDelegation($user, ['prefix' => '_certum', 'zone' => 'www.example.com', 'proxy_domain' => 'new.example.net']);
    $frozen = $root->label.'.old.example.net';
    $cert = $this->createTestCert($order, [
        'alternative_names' => 'www.example.com,example.com',
        'dcv' => ['method' => 'txt', 'is_delegate' => true, 'ca' => 'certum'],
        'validation' => [
            [
                'domain' => 'www.example.com', 'host' => '_certum.www', 'value' => 'WwwToken',
                'delegation_id' => $www->id, 'delegation_target' => $www->target_fqdn, 'auto_txt_written' => true,
            ],
            [
                'domain' => 'example.com', 'host' => '_certum', 'value' => 'RootToken',
                'delegation_id' => $root->id, 'delegation_target' => $frozen, 'auto_txt_written' => true,
            ],
        ],
    ]);

    $dns = Mockery::mock(DelegationDnsService::class);
    $dns->shouldReceive('setTxtByLabel')->once()->with('old.example.net', $root->label, ['WwwToken'])->andReturnTrue();
    (new ReflectionProperty($this->service, 'dnsService'))->setValue($this->service, $dns);
    expect($this->service->handleOrder($order->fresh()))->toBeTrue()
        ->and($cert->fresh()->validation[0])->toMatchArray([
            'host' => '_certum', 'delegation_id' => $root->id, 'delegation_zone' => 'example.com',
            'delegation_target' => $frozen, 'auto_txt_written' => true,
        ]);
});
