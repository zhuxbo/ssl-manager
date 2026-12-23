<?php

use App\Models\CnameDelegation;
use App\Models\Setting;
use App\Models\SettingGroup;
use App\Services\Delegation\CnameDelegationService;
use App\Services\Delegation\DelegationConfigService;
use App\Services\Delegation\DnsResolver;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;
use Tests\Traits\CreatesTestData;

uses(TestCase::class, CreatesTestData::class, RefreshDatabase::class)->group('database');

function configureCnameDelegationProxyDomain(string $domain): void
{
    $configService = app(DelegationConfigService::class);
    $domain = $configService->normalizeDomain($domain);
    $group = SettingGroup::firstOrCreate(
        ['name' => 'delegation'],
        ['title' => '委托设置', 'description' => null, 'weight' => 1],
    );

    Setting::firstOrCreate(
        ['group_id' => $group->id, 'key' => 'delegationDomain'],
        [
            'type' => 'string',
            'options' => null,
            'is_multiple' => false,
            'value' => '',
            'description' => '默认代理域',
            'weight' => 1,
        ],
    );

    Setting::updateOrCreate(
        ['group_id' => $group->id, 'key' => $configService->keyForDomain($domain)],
        [
            'type' => 'array',
            'options' => null,
            'is_multiple' => false,
            'value' => [
                'domain' => $domain,
                'provider' => 'cloudflare',
                'apiToken' => 'test-token',
                'zoneId' => 'test-zone',
            ],
            'description' => '测试委托代理域',
            'weight' => 2,
        ],
    );
    Setting::setValue('delegation', 'delegationDomain', $domain);
}

beforeEach(function () {
    $this->seed = true;
    $this->seeder = DatabaseSeeder::class;
    $this->service = new CnameDelegationService;
    configureCnameDelegationProxyDomain('proxy.example.com');
});

/**
 * 确定性化 probeValidity 的 DNS 探测：清空 dnsTools（不打外部 URL）+ 注入三态 DnsResolver 桩。
 * null=不可达 / []=权威无记录（invalid）/ 命中目标=valid。避免依赖真实网络（反模式 15）。
 */
function serviceCnameProbeStub(?array $cnameRecords): void
{
    Cache::put('setting:group_name:site', [], 3600); // 无 dnsTools → 仅本地渠道
    $stub = Mockery::mock(DnsResolver::class);
    $stub->shouldReceive('cnameRecords')->andReturn($cnameRecords);
    app()->instance(DnsResolver::class, $stub);
}

// ==================== createOrGet ====================

test('create or get creates new delegation', function () {
    $user = $this->createTestUser();

    $delegation = $this->service->createOrGet($user->id, 'example.com', '_dnsauth');

    expect($delegation)->toBeInstanceOf(CnameDelegation::class);
    expect($delegation->user_id)->toBe($user->id);
    expect($delegation->zone)->toBe('example.com');
    expect($delegation->prefix)->toBe('_dnsauth');
    expect($delegation->proxy_domain)->toBe('proxy.example.com');
    expect($delegation->label)->not->toBeEmpty();
    expect(strlen($delegation->label))->toBe(32);
    expect($delegation->valid)->toBeFalse();
});

test('automatic create or get keeps the existing proxy domain after default switches', function () {
    $user = $this->createTestUser();
    $existing = $this->service->createOrGet($user->id, 'example.com', '_dnsauth');

    configureCnameDelegationProxyDomain('new.example.net');

    $current = $this->service->createOrGet($user->id, 'example.com', '_dnsauth');

    expect($current->id)->toBe($existing->id)
        ->and($current->proxy_domain)->toBe('proxy.example.com');
});

test('create or get rejects a missing default proxy domain', function () {
    $user = $this->createTestUser();
    Setting::setValue('delegation', 'delegationDomain', '');

    expect(fn () => $this->service->createOrGet($user->id, 'example.com', '_dnsauth'))
        ->toThrow(RuntimeException::class, '默认委托代理域未配置或配置无效');
});

test('create or get rejects an unconfigured default proxy domain', function () {
    $user = $this->createTestUser();
    Setting::setValue('delegation', 'delegationDomain', 'missing.example.com');

    expect(fn () => $this->service->createOrGet($user->id, 'example.com', '_dnsauth'))
        ->toThrow(RuntimeException::class, '默认委托代理域未配置或配置无效');
});

test('create or get returns existing delegation', function () {
    $user = $this->createTestUser();

    $delegation1 = $this->service->createOrGet($user->id, 'example.com', '_dnsauth');
    $delegation2 = $this->service->createOrGet($user->id, 'example.com', '_dnsauth');

    expect($delegation2->id)->toBe($delegation1->id);
});

test('create or get normalizes domain to lowercase', function () {
    $user = $this->createTestUser();

    $delegation = $this->service->createOrGet($user->id, 'EXAMPLE.COM', '_dnsauth');

    expect($delegation->zone)->toBe('example.com');
});

test('create or get stores idn as unicode', function () {
    $user = $this->createTestUser();

    $delegation = $this->service->createOrGet($user->id, '中文.com', '_dnsauth');

    expect($delegation->zone)->toBe('中文.com');
});

test('create or get converts punycode input to unicode', function () {
    $user = $this->createTestUser();

    $delegation = $this->service->createOrGet($user->id, 'xn--fiq228c.com', '_dnsauth');

    expect($delegation->zone)->toBe('中文.com');
});

test('create or get generates unique label per user', function () {
    $user1 = $this->createTestUser();
    $user2 = $this->createTestUser();

    $delegation1 = $this->service->createOrGet($user1->id, 'example.com', '_dnsauth');
    $delegation2 = $this->service->createOrGet($user2->id, 'example.com', '_dnsauth');

    expect($delegation2->label)->not->toBe($delegation1->label);
});

test('create or get different prefixes create different delegations', function () {
    $user = $this->createTestUser();

    $delegation1 = $this->service->createOrGet($user->id, 'example.com', '_dnsauth');
    $delegation2 = $this->service->createOrGet($user->id, 'example.com', '_pki-validation');

    expect($delegation2->id)->not->toBe($delegation1->id);
});

test('find delegation returns exact match', function () {
    $user = $this->createTestUser();
    $created = $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'prefix' => '_dnsauth',
    ]);

    // digicert → _dnsauth
    $found = $this->service->findDelegation($user->id, 'example.com', 'digicert');

    expect($found)->not->toBeNull();
    expect($found->id)->toBe($created->id);
});

test('find delegation strips wildcard prefix', function () {
    $user = $this->createTestUser();
    $created = $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'prefix' => '_dnsauth',
    ]);

    $found = $this->service->findDelegation($user->id, '*.example.com', 'digicert');

    expect($found)->not->toBeNull();
    expect($found->id)->toBe($created->id);
});

test('find delegation dnsauth ca does not fall back non-www subdomain to root for single domain', function () {
    $user = $this->createTestUser();
    $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'prefix' => '_dnsauth',
    ]);

    expect($this->service->findDelegation($user->id, 'sub.example.com', 'digicert', true))->toBeNull();

    $sub = $this->createTestDelegation($user, [
        'zone' => 'sub.example.com',
        'prefix' => '_dnsauth',
    ]);

    expect($this->service->findDelegation($user->id, 'sub.example.com', 'digicert', true)?->id)->toBe($sub->id);
});

test('find delegation dnsauth ca normalizes www to root for single domain', function () {
    $user = $this->createTestUser();
    $created = $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'prefix' => '_dnsauth',
    ]);

    $found = $this->service->findDelegation($user->id, 'www.example.com', 'digicert', true);

    expect($found)->not->toBeNull();
    expect($found->id)->toBe($created->id);
});

test('find delegation sectigo does not fall back non-www subdomain to root for single domain', function () {
    $user = $this->createTestUser();
    $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'prefix' => '_pki-validation',
    ]);

    expect($this->service->findDelegation($user->id, 'sub.example.com', 'sectigo', true))->toBeNull();

    $sub = $this->createTestDelegation($user, [
        'zone' => 'sub.example.com',
        'prefix' => '_pki-validation',
    ]);

    expect($this->service->findDelegation($user->id, 'sub.example.com', 'sectigo', true)?->id)->toBe($sub->id);
});

test('find delegation prefers subdomain over root', function () {
    $user = $this->createTestUser();
    $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'prefix' => '_pki-validation',
    ]);
    $subDelegation = $this->createTestDelegation($user, [
        'zone' => 'sub.example.com',
        'prefix' => '_pki-validation',
    ]);

    $found = $this->service->findDelegation($user->id, 'sub.example.com', 'sectigo');

    expect($found->id)->toBe($subDelegation->id);
});

test('find delegation returns null when not found', function () {
    $user = $this->createTestUser();

    $found = $this->service->findDelegation($user->id, 'notexist.com', 'digicert');

    expect($found)->toBeNull();
});

test('find delegation derives prefix from ca', function () {
    $user = $this->createTestUser();
    // 同 zone 不同 prefix，确认 ca 派生 prefix 正确隔离
    $sectigoDelegation = $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'prefix' => '_pki-validation',
    ]);
    $certumDelegation = $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'prefix' => '_certum',
    ]);

    expect($this->service->findDelegation($user->id, 'example.com', 'sectigo')->id)
        ->toBe($sectigoDelegation->id);
    expect($this->service->findDelegation($user->id, 'example.com', 'certum')->id)
        ->toBe($certumDelegation->id);
});

// ==================== findValidDelegation（传 ca，仅返回 valid=true） ====================

test('find valid delegation returns only valid', function () {
    $user = $this->createTestUser();
    $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'prefix' => '_dnsauth',
        'valid' => true,
    ]);

    $found = $this->service->findValidDelegation($user->id, 'example.com', 'digicert');

    expect($found)->not->toBeNull();
    expect($found->valid)->toBeTrue();
});

test('find valid delegation returns null for invalid', function () {
    $user = $this->createTestUser();
    $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'prefix' => '_dnsauth',
        'valid' => false,
    ]);

    $found = $this->service->findValidDelegation($user->id, 'example.com', 'digicert');

    expect($found)->toBeNull();
});

test('find valid delegation dnsauth ca normalizes www to root for single domain', function () {
    $user = $this->createTestUser();
    $created = $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'prefix' => '_dnsauth',
        'valid' => true,
    ]);

    $found = $this->service->findValidDelegation($user->id, 'www.example.com', 'digicert', true);

    expect($found)->not->toBeNull();
    expect($found->id)->toBe($created->id);
});

// ==================== checkAndUpdateValidity（组合，签名保持）====================

test('check and update validity returns boolean', function () {
    serviceCnameProbeStub([]); // 权威无记录 → invalid（确定性，不依赖真实 DNS）
    $user = $this->createTestUser();
    $delegation = $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'prefix' => '_dnsauth',
        'valid' => false,
        'fail_count' => 3,
    ]);

    $result = $this->service->checkAndUpdateValidity($delegation);

    expect($result)->toBeBool();
    expect($delegation->last_checked_at)->not->toBeNull();
});

test('check and update validity failure increments fail count', function () {
    serviceCnameProbeStub([]); // 权威无记录 → invalid → fail_count++
    $user = $this->createTestUser();
    $delegation = $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'prefix' => '_dnsauth',
        'valid' => true,
        'fail_count' => 0,
    ]);

    $result = $this->service->checkAndUpdateValidity($delegation);

    $delegation->refresh();
    expect($result)->toBeFalse();
    expect($delegation->valid)->toBeFalse();
    expect($delegation->fail_count)->toBeGreaterThan(0);
});

test('check and update validity caps fail count at 100', function () {
    serviceCnameProbeStub([]); // 权威无记录 → invalid

    $user = $this->createTestUser();

    // 99 → 失败一次 → 100
    $d99 = $this->createTestDelegation($user, [
        'zone' => 'example99.com',
        'prefix' => '_dnsauth',
        'valid' => true,
        'fail_count' => 99,
    ]);
    $this->service->checkAndUpdateValidity($d99);
    $d99->refresh();
    expect($d99->fail_count)->toBe(100);

    // 100 → 失败一次 → 仍然 100（不会溢出到 101，防 TINYINT 越界）
    $d100 = $this->createTestDelegation($user, [
        'zone' => 'example100.com',
        'prefix' => '_dnsauth',
        'valid' => true,
        'fail_count' => 100,
    ]);
    $this->service->checkAndUpdateValidity($d100);
    $d100->refresh();
    expect($d100->fail_count)->toBe(100);
});

test('check and update validity unreachable 冻结 fail_count（不误计数）', function () {
    serviceCnameProbeStub(null); // 死解析器/不可达 → unreachable
    $user = $this->createTestUser();
    $delegation = $this->createTestDelegation($user, [
        'zone' => 'frozen.com',
        'prefix' => '_dnsauth',
        'valid' => true,
        'fail_count' => 1,
    ]);

    $result = $this->service->checkAndUpdateValidity($delegation);

    $delegation->refresh();
    expect($result)->toBeFalse()                    // fail-safe：不可达返 false
        ->and($delegation->fail_count)->toBe(1)     // 冻结：不递增
        ->and($delegation->valid)->toBeTrue()       // 冻结：不翻 false
        ->and($delegation->last_checked_at)->not->toBeNull(); // 仅留痕
});

test('check and update validity falls back from default to another complete delegation domain', function () {
    configureCnameDelegationProxyDomain('old.example.net');
    Setting::setValue('delegation', 'delegationDomain', 'proxy.example.com');

    $user = $this->createTestUser();
    $delegation = $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'prefix' => '_dnsauth',
        'proxy_domain' => 'proxy.example.com',
        'valid' => false,
    ]);

    Cache::put('setting:group_name:site', [], 3600);
    $resolver = Mockery::mock(DnsResolver::class);
    $resolver->shouldReceive('cnameRecords')
        ->andReturn([$delegation->label.'.old.example.net']);
    app()->instance(DnsResolver::class, $resolver);

    expect($this->service->checkAndUpdateValidity($delegation))->toBeTrue();

    $delegation->refresh();
    expect($delegation->proxy_domain)->toBe('old.example.net')
        ->and($delegation->valid)->toBeTrue();
});

test('check and update validity prefers the complete default domain when multiple targets resolve', function () {
    configureCnameDelegationProxyDomain('old.example.net');
    Setting::setValue('delegation', 'delegationDomain', 'proxy.example.com');

    $user = $this->createTestUser();
    $delegation = $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'prefix' => '_dnsauth',
        'proxy_domain' => 'old.example.net',
        'valid' => true,
    ]);

    Cache::put('setting:group_name:site', [], 3600);
    $resolver = Mockery::mock(DnsResolver::class);
    $resolver->shouldReceive('cnameRecords')
        ->andReturn([
            $delegation->label.'.old.example.net',
            $delegation->label.'.proxy.example.com',
        ]);
    app()->instance(DnsResolver::class, $resolver);

    expect($this->service->checkAndUpdateValidity($delegation))->toBeTrue();

    $delegation->refresh();
    expect($delegation->proxy_domain)->toBe('proxy.example.com')
        ->and($delegation->valid)->toBeTrue();
});

// ==================== applyProbeOutcome（三态落库直测）====================

test('apply probe outcome valid → valid=true + 归零 + 清 last_error', function () {
    $user = $this->createTestUser();
    $delegation = $this->createTestDelegation($user, [
        'zone' => 'v.com',
        'prefix' => '_dnsauth',
        'valid' => false,
        'fail_count' => 3,
        'last_error' => 'prev error',
    ]);

    $result = $this->service->applyProbeOutcome($delegation, 'valid');

    $delegation->refresh();
    expect($result)->toBeTrue()
        ->and($delegation->valid)->toBeTrue()
        ->and($delegation->fail_count)->toBe(0)
        ->and($delegation->last_error)->toBe('');
});

test('apply probe outcome invalid → valid=false + fail_count++ + 固定 last_error（不含原始异常）', function () {
    $user = $this->createTestUser();
    $delegation = $this->createTestDelegation($user, [
        'zone' => 'i.com',
        'prefix' => '_dnsauth',
        'valid' => true,
        'fail_count' => 1,
    ]);

    $result = $this->service->applyProbeOutcome($delegation, 'invalid');

    $delegation->refresh();
    expect($result)->toBeFalse()
        ->and($delegation->valid)->toBeFalse()
        ->and($delegation->fail_count)->toBe(2)
        ->and($delegation->last_error)->toBe(CnameDelegationService::INVALID_LAST_ERROR);
});

test('apply probe outcome unreachable → 冻结 valid/fail_count/last_error（分档核心回归护栏）', function () {
    $user = $this->createTestUser();
    $delegation = $this->createTestDelegation($user, [
        'zone' => 'u.com',
        'prefix' => '_dnsauth',
        'valid' => true,
        'fail_count' => 4,
        'last_error' => 'prev',
    ]);

    $result = $this->service->applyProbeOutcome($delegation, 'unreachable');

    $delegation->refresh();
    expect($result)->toBeFalse()
        ->and($delegation->valid)->toBeTrue()        // 冻结
        ->and($delegation->fail_count)->toBe(4)       // 冻结（不 ++）
        ->and($delegation->last_error)->toBe('prev')  // 冻结
        ->and($delegation->last_checked_at)->not->toBeNull(); // 仅留痕更新
});

test('apply probe outcome invalid caps fail_count at 100', function () {
    $user = $this->createTestUser();
    $delegation = $this->createTestDelegation($user, [
        'zone' => 'cap.com',
        'prefix' => '_dnsauth',
        'valid' => false,
        'fail_count' => 100,
    ]);

    $this->service->applyProbeOutcome($delegation, 'invalid');

    $delegation->refresh();
    expect($delegation->fail_count)->toBe(100); // 硬截断，不溢出
});

// ==================== withCnameGuide ====================

test('with cname guide', function () {
    $user = $this->createTestUser();
    $delegation = $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'prefix' => '_dnsauth',
        'proxy_domain' => 'proxy.example.com',
    ]);

    $result = $this->service->withCnameGuide($delegation);

    expect($result)->toHaveKey('cname_to');
    expect($result['cname_to']['host'])->toBe('_dnsauth.example.com');
    expect($result['cname_to']['value'])->toBe("{$delegation->label}.proxy.example.com");
});

// ==================== update ====================

test('update regen label', function () {
    $user = $this->createTestUser();
    $delegation = $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'prefix' => '_dnsauth',
        'valid' => true,
    ]);
    $oldLabel = $delegation->label;

    $updated = $this->service->update($user->id, $delegation->id, ['regen_label' => true]);

    // 注意：由于 label 生成使用相同的输入，新 label 可能相同
    // 但 valid 应该被重置
    expect($updated->valid)->toBeFalse();
    expect($updated->fail_count)->toBe(0);
});

test('update throws exception for other user', function () {
    $user1 = $this->createTestUser();
    $user2 = $this->createTestUser();
    $delegation = $this->createTestDelegation($user1, [
        'zone' => 'example.com',
        'prefix' => '_dnsauth',
    ]);

    $this->service->update($user2->id, $delegation->id, ['regen_label' => true]);
})->throws(ModelNotFoundException::class);

// ==================== findExact（精确 zone+prefix 对，无推断/回落） ====================

test('find exact matches exact zone and prefix', function () {
    $user = $this->createTestUser();
    $created = $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'prefix' => '_dnsauth',
    ]);

    $found = $this->service->findExact($user->id, 'example.com', '_dnsauth');

    expect($found)->not->toBeNull();
    expect($found->id)->toBe($created->id);
});

test('find exact does not fall back to root domain', function () {
    $user = $this->createTestUser();
    $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'prefix' => '_pki-validation',
    ]);

    // findExact 永不回落：子域查不到根域记录
    $found = $this->service->findExact($user->id, 'sub.example.com', '_pki-validation');

    expect($found)->toBeNull();
});

test('find exact does not normalize www', function () {
    $user = $this->createTestUser();
    $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'prefix' => '_pki-validation',
    ]);

    // findExact 不做 www 归一：www.example.com 查不到 example.com 记录
    $found = $this->service->findExact($user->id, 'www.example.com', '_pki-validation');

    expect($found)->toBeNull();
});

test('find exact respects only valid flag', function () {
    $user = $this->createTestUser();
    $this->createTestDelegation($user, [
        'zone' => 'example.com',
        'prefix' => '_dnsauth',
        'valid' => false,
    ]);

    expect($this->service->findExact($user->id, 'example.com', '_dnsauth', false))->not->toBeNull();
    expect($this->service->findExact($user->id, 'example.com', '_dnsauth', true))->toBeNull();
});

// ==================== getDelegationPrefixForCa / isExactForCa（config 驱动） ====================

test('get delegation prefix for ca reads config', function () {
    expect(CnameDelegationService::getDelegationPrefixForCa('sectigo'))->toBe('_pki-validation');
    expect(CnameDelegationService::getDelegationPrefixForCa('certum'))->toBe('_certum');
    expect(CnameDelegationService::getDelegationPrefixForCa('digicert'))->toBe('_dnsauth');
});

test('get delegation prefix for ca falls back to default for unknown ca', function () {
    expect(CnameDelegationService::getDelegationPrefixForCa('unknown'))->toBe('_dnsauth');
    expect(CnameDelegationService::getDelegationPrefixForCa(''))->toBe('_dnsauth');
    // comodo 不在 ca_map（用户定稿移除），回落 default _dnsauth
    expect(CnameDelegationService::getDelegationPrefixForCa('comodo'))->toBe('_dnsauth');
});

// ==================== supportedPrefixes（config 派生白名单） ====================

test('supported prefixes derives from config and dedups', function () {
    $prefixes = CnameDelegationService::supportedPrefixes();

    // 包含三种实际前缀（多个 _dnsauth 系 ca 去重后仅一个）
    expect($prefixes)->toContain('_pki-validation');
    expect($prefixes)->toContain('_certum');
    expect($prefixes)->toContain('_dnsauth');
    // _dnsauth 去重：6 家显式 + default 都是 _dnsauth，只出现一次
    expect(array_count_values($prefixes)['_dnsauth'])->toBe(1);
});

test('委托对所有产品与 CA 按同一规则计算验证域', function (string $domains, string $ca, bool $single, array $expected) {
    expect(CnameDelegationService::requiredZones($domains, $ca, $single))->toBe($expected);
})->with([
    ['www.example.co.uk', 'sectigo', true, ['example.co.uk']],
    ['app.example.com', 'sectigo', true, ['app.example.com']],
    ['*.www.example.com', 'sectigo', true, ['www.example.com']],
    ['shop.example.com', 'digicert', true, ['shop.example.com']],
    ['www.example.com', 'digicert', true, ['example.com']],
    ['example.com', 'Certum', true, ['example.com']],
    ['www.example.com', 'Certum', true, ['example.com']],
    ['example.com,www.example.com', 'Certum', true, ['example.com']],
    ['www.api.example.com', 'Certum', true, ['www.api.example.com']],
    ['wwww.b.example.com', 'sectigo', false, ['wwww.b.example.com']],
    ['wwww.example.com', 'digicert', true, ['wwww.example.com']],
    ['WWW.A.B.EXAMPLE.CO.UK.,*.a.b.example.co.uk,a.b.example.co.uk', 'unknown', false, ['www.a.b.example.co.uk', 'a.b.example.co.uk']],
    ['a.www.example.com', 'digicert', false, ['a.www.example.com']],
    ['www.www.example.com', 'sectigo', false, ['www.www.example.com']],
    ['www.com', 'certum', true, ['www.com']],
    ['*.www.example.com', 'Certum', true, ['www.example.com']],
    ['*.example.com,example.com', 'Certum', true, ['example.com']],
    ['shop.example.com', 'Certum', true, ['shop.example.com']],
    ['www.example.com,api.example.com', 'sectigo', false, ['example.com', 'api.example.com']],
    ['WWW.XN--FIQ228C.COM.', 'certum', false, ['中文.com']],
]);

test('多域名子域独立保存状态且与根域共用 label，保留已有精确域的历史目标', function () {
    $user = $this->createTestUser();
    $root = $this->service->createOrGet($user->id, 'example.com', '_certum');
    $root->update(['valid' => true, 'label' => str_repeat('a', 64)]);
    expect($this->service->findDelegation($user->id, 'www.example.com', 'certum')->id)->toBe($root->id);
    $shop = $this->service->createOrGet($user->id, 'shop.example.com', '_certum');
    $legacy = $this->createTestDelegation($user, ['zone' => 'api.example.com', 'prefix' => '_certum']);
    expect($shop->id)->not->toBe($root->id)
        ->and($shop->label)->toBe($root->label)
        ->and($shop->valid)->toBeFalse()
        ->and($this->service->createOrGet($user->id, 'api.example.com', '_certum')->target_fqdn)->toBe($legacy->target_fqdn);
});

test('切换默认代理域后自动续签新建子域沿用根域原代理域，手工新建使用当前新默认代理域', function () {
    $user = $this->createTestUser();
    $root = $this->service->createOrGet($user->id, 'example.com', '_certum');
    expect($root->proxy_domain)->toBe('proxy.example.com');

    // 新增并切换到新默认代理域，旧代理域仍在配置中（即使根域委托当前 valid=false 也不影响自动续签继承原域）
    $root->update(['valid' => false]);
    configureCnameDelegationProxyDomain('new.example.net');

    // 手工发起：使用当前新默认代理域
    $manualSub = $this->service->createOrGet($user->id, 'manual.example.com', '_certum');
    expect($manualSub->label)->toBe($root->label)
        ->and($manualSub->proxy_domain)->toBe('new.example.net');

    // 自动续签发起（inheritRootProxyDomain=true）：沿用根域原代理域
    $www = $this->service->createOrGet($user->id, 'www.example.com', '_certum', inheritRootProxyDomain: true);
    expect($www->label)->toBe($root->label)
        ->and($www->proxy_domain)->toBe('proxy.example.com')
        ->and($www->target_fqdn)->toBe($root->target_fqdn);

    // 根域指向已移除配置的旧代理域时，自动续签新建子域安全回落当前默认域
    $root->update(['proxy_domain' => 'retired.example.org']);
    $api = $this->service->createOrGet($user->id, 'api.example.com', '_certum', inheritRootProxyDomain: true);
    expect($api->label)->toBe($root->label)
        ->and($api->proxy_domain)->toBe('new.example.net');

    // 根域 proxy_domain 为 null（旧版升级遗留）或畸形域名时，安全回落默认域不抛 TypeError/InvalidArgumentException
    $root->update(['proxy_domain' => null]);
    $mail = $this->service->createOrGet($user->id, 'mail.example.com', '_certum', inheritRootProxyDomain: true);
    expect($mail->label)->toBe($root->label)
        ->and($mail->proxy_domain)->toBe('new.example.net');

    $root->update(['proxy_domain' => 'invalid domain!!']);
    $cdn = $this->service->createOrGet($user->id, 'cdn.example.com', '_certum', inheritRootProxyDomain: true);
    expect($cdn->label)->toBe($root->label)
        ->and($cdn->proxy_domain)->toBe('new.example.net');
});

test('补齐条目保留逐 SAN 的凭据边界与独立委托状态', function (string $domains, bool $single, string $reported, string $missing) {
    $user = $this->createTestUser();
    $reportedZone = CnameDelegationService::resolveZone($reported, 'certum', $single);
    $existing = $this->service->createOrGet($user->id, $reportedZone, '_certum');
    $existing->update(['valid' => true]);
    $rows = $this->service->completeValidation(
        $user->id, $domains, [['domain' => $reported, 'method' => 'txt', 'value' => 'PrivateToken']],
        ['ca' => 'certum', 'is_delegate' => true, 'method' => 'txt'], $single,
    );
    $rows = collect($rows)->keyBy('domain');
    expect($rows)->toHaveCount(2)
        ->and($rows[$reported]['value'])->toBe('PrivateToken')
        ->and($rows[$missing])->not->toHaveKey('value');
    expect($rows[$missing]['delegation_id'])->toBe($rows[$reported]['delegation_id'])
        ->and($rows[$missing]['delegation_valid'])->toBeTrue();
})->with([
    ['example.com,www.example.com', true, 'example.com', 'www.example.com'],
    ['*.example.com,example.com', false, '*.example.com', 'example.com'],
]);

test('多级 www 使用完整委托域，通配符与父域共用委托并保留独立挑战', function () {
    $user = $this->createTestUser();
    $rows = $this->service->completeValidation(
        $user->id, 'api.example.com,www.api.example.com,*.api.example.com', [
            ['domain' => 'api.example.com', 'host' => '_dnsauth.api', 'value' => 'ParentToken'],
            ['domain' => 'www.api.example.com', 'host' => '_dnsauth.www.api', 'value' => 'WwwToken'],
            ['domain' => '*.api.example.com', 'host' => '_dnsauth.api', 'value' => 'WildcardToken'],
        ], ['ca' => 'digicert', 'method' => 'txt', 'is_delegate' => true], false,
    );
    expect($rows[1]['delegation_id'])->not->toBe($rows[0]['delegation_id'])
        ->and($rows[2]['delegation_id'])->toBe($rows[0]['delegation_id'])
        ->and(array_column($rows, 'host'))->toBe(['_dnsauth.api', '_dnsauth.www.api', '_dnsauth.api'])
        ->and(array_column($rows, 'value'))->toBe(['ParentToken', 'WwwToken', 'WildcardToken']);
});

test('多级 www 缺少挑战时不能沿用父域的 TXT 值', function () {
    $user = $this->createTestUser();
    $rows = $this->service->completeValidation(
        $user->id, 'b.example.com,www.b.example.com',
        [['domain' => 'b.example.com', 'host' => '_certum.b', 'value' => 'ParentToken']],
        ['ca' => 'certum', 'method' => 'txt', 'is_delegate' => true], false,
    );
    expect($rows[1])->not->toHaveKey('value')
        ->and($rows[1]['delegation_zone'])->toBe('www.b.example.com');
});

test('独立补齐委托时唯一通配符别名不会再回落根域', function () {
    $user = $this->createTestUser();
    $rows = $this->service->completeValidation(
        $user->id, '*.www.example.com',
        [['domain' => 'www.example.com', 'host' => '_dnsauth.www', 'value' => 'WildcardToken']],
        ['ca' => 'digicert', 'method' => 'txt', 'is_delegate' => true], true,
    );
    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray([
            'domain' => '*.www.example.com', 'delegation_zone' => 'www.example.com',
            'host' => '_dnsauth.www', 'value' => 'WildcardToken',
        ]);
});
