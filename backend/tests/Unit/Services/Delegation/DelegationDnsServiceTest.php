<?php

declare(strict_types=1);

use App\Models\Admin;
use App\Models\Setting;
use App\Models\SettingGroup;
use App\Services\Delegation\DelegationConfigService;
use App\Services\Delegation\DelegationDnsService;
use App\Services\Delegation\Dns\DelegationDnsProvider;
use App\Services\Delegation\Dns\DelegationDnsProviderFactory;
use App\Services\Delegation\Dns\DnsProviderException;
use App\Services\Notification\DTOs\NotificationIntent;
use App\Services\Notification\NotificationCenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    Cache::store('runtime')->flush();
    $group = SettingGroup::factory()->create(['name' => 'delegation']);
    Setting::create([
        'group_id' => $group->id,
        'key' => 'cloudflare',
        'type' => 'array',
        'value' => [
            'provider' => 'cloudflare',
            'domain' => 'proxy.example.com',
            'zoneId' => 'zone-id',
            'apiToken' => 'never-log-api-token',
        ],
    ]);
});

afterEach(function () {
    Mockery::close();
});

function delegationDnsServiceWith(DelegationDnsProvider $provider): DelegationDnsService
{
    $factory = Mockery::mock(DelegationDnsProviderFactory::class);
    $factory->shouldReceive('make')
        ->with(Mockery::on(fn (array $config) => $config['domain'] === 'proxy.example.com'))
        ->andReturn($provider);

    return new DelegationDnsService($factory, new DelegationConfigService);
}

test('setTxtByLabel 按域选择 provider 并去重写入值', function () {
    $provider = Mockery::mock(DelegationDnsProvider::class);
    $provider->shouldReceive('upsertTxt')
        ->once()
        ->with('abc123hash', ['challenge-value-1'])
        ->andReturn(true);

    expect(delegationDnsServiceWith($provider)->setTxtByLabel(
        'proxy.example.com',
        'abc123hash',
        ['challenge-value-1', 'challenge-value-1'],
    ))->toBeTrue();
});

test('setTxtByLabel 参数为空时返回 false', function () {
    $factory = Mockery::mock(DelegationDnsProviderFactory::class);
    $factory->shouldNotReceive('make');
    $service = new DelegationDnsService($factory, new DelegationConfigService);

    expect($service->setTxtByLabel('', 'label', ['value']))->toBeFalse()
        ->and($service->setTxtByLabel('proxy.example.com', '', ['value']))->toBeFalse()
        ->and($service->setTxtByLabel('proxy.example.com', 'label', []))->toBeFalse();
});

test('订单写入异常转为 false 且日志不泄露凭据', function () {
    $secret = 'never-log-api-token';
    $provider = Mockery::mock(DelegationDnsProvider::class);
    $provider->shouldReceive('upsertTxt')
        ->once()
        ->andThrow(new RuntimeException('remote failed '.$secret));
    Log::spy();

    expect(delegationDnsServiceWith($provider)->setTxtByLabel(
        'proxy.example.com',
        'abc123hash',
        ['value'],
    ))->toBeFalse();

    Log::shouldHaveReceived('error')->once()->withArgs(function (string $message, array $context) use ($secret) {
        return $message === '委托 TXT 记录写入失败'
            && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), $secret);
    });
});

test('按域查询全部 TXT 并原样返回 provider 结果', function () {
    $records = [['id' => 'r1', 'name' => 'label', 'value' => 'value']];
    $provider = Mockery::mock(DelegationDnsProvider::class);
    $provider->shouldReceive('allTxt')->once()->andReturn($records);

    expect(delegationDnsServiceWith($provider)->getAllTxtRecords('proxy.example.com'))->toBe($records);
});

test('cleanup 查询异常保持抛出', function () {
    $provider = Mockery::mock(DelegationDnsProvider::class);
    $provider->shouldReceive('allTxt')->once()->andThrow(new RuntimeException('query failed'));

    expect(fn () => delegationDnsServiceWith($provider)->getAllTxtRecords('proxy.example.com'))
        ->toThrow(RuntimeException::class, 'query failed');
});

test('按域删除 label 下全部 TXT 值', function () {
    $provider = Mockery::mock(DelegationDnsProvider::class);
    $provider->shouldReceive('deleteTxt')->once()->with('abc123hash');

    delegationDnsServiceWith($provider)->deleteTxtByLabel('proxy.example.com', 'abc123hash');
});

test('按记录 ID 精确删除且成功时不重新枚举', function () {
    $provider = Mockery::mock(DelegationDnsProvider::class);
    $provider->shouldReceive('deleteRecords')->once()->with(['r1']);
    $provider->shouldReceive('deleteRecords')->once()->with(['r2']);
    $provider->shouldNotReceive('allTxt');

    delegationDnsServiceWith($provider)->deleteRecords('proxy.example.com', ['r1', 'r1', 'r2']);
});

test('并发方已删除同一记录时重新枚举确认缺失并幂等成功', function () {
    $provider = Mockery::mock(DelegationDnsProvider::class);
    $provider->shouldReceive('deleteRecords')
        ->once()->with(['r1'])
        ->andThrow(new RuntimeException('record disappeared'));
    $provider->shouldReceive('allTxt')->once()->andReturn([
        ['id' => 'r2', 'name' => str_repeat('a', 32), 'value' => 'other', 'changed_at' => 1],
    ]);

    delegationDnsServiceWith($provider)->deleteRecords('proxy.example.com', ['r1']);
});

test('删除失败且记录仍存在时保持失败关闭', function () {
    $provider = Mockery::mock(DelegationDnsProvider::class);
    $provider->shouldReceive('deleteRecords')
        ->once()->with(['r1'])
        ->andThrow(new RuntimeException('permission denied'));
    $provider->shouldReceive('allTxt')->once()->andReturn([
        ['id' => 'r1', 'name' => str_repeat('a', 32), 'value' => 'token', 'changed_at' => 1],
    ]);

    expect(fn () => delegationDnsServiceWith($provider)->deleteRecords('proxy.example.com', ['r1']))
        ->toThrow(RuntimeException::class, 'permission denied');
});

test('写入保留安全错误原因并在下一次成功时清空', function () {
    $provider = Mockery::mock(DelegationDnsProvider::class);
    $provider->shouldReceive('upsertTxt')->once()->ordered()
        ->andThrow(new DnsProviderException('Aliyun DNS AddDomainRecord：解析记录已存在'));
    $provider->shouldReceive('upsertTxt')->once()->ordered()->andReturnTrue();
    $service = delegationDnsServiceWith($provider);

    expect($service->setTxtByLabel('proxy.example.com', 'label', ['value']))->toBeFalse()
        ->and($service->lastError())->toBe('Aliyun DNS AddDomainRecord：解析记录已存在');
    expect($service->setTxtByLabel('proxy.example.com', 'label', ['value']))->toBeTrue()
        ->and($service->lastError())->toBeNull();
});

test('代理域连续写入 TXT 失败达阈值发去重管理员告警，成功后复位', function () {
    Admin::factory()->create(['email' => 'ops@example.com']);
    $dispatched = [];
    $center = Mockery::mock(NotificationCenter::class);
    $center->shouldReceive('dispatch')
        ->andReturnUsing(function (NotificationIntent $intent) use (&$dispatched) {
            $dispatched[] = $intent;

            return [];
        });
    app()->instance(NotificationCenter::class, $center);

    $provider = Mockery::mock(DelegationDnsProvider::class);
    $provider->shouldReceive('upsertTxt')->times(3)->ordered()
        ->andThrow(new DnsProviderException('Cloudflare DNS 鉴权失败（HTTP 403）'));
    $provider->shouldReceive('upsertTxt')->once()->ordered()->andReturnTrue();
    $provider->shouldReceive('upsertTxt')->times(2)->ordered()
        ->andThrow(new RuntimeException('raw boom never-log-api-token'));
    $service = delegationDnsServiceWith($provider);

    // 第 1 次失败：过滤瞬断，不告警
    expect($service->setTxtByLabel('proxy.example.com', 'label', ['v1']))->toBeFalse();
    expect($dispatched)->toHaveCount(0);

    // 第 2 次连续失败：触发 SystemAlert
    expect($service->setTxtByLabel('proxy.example.com', 'label', ['v1']))->toBeFalse();
    expect($dispatched)->toHaveCount(1)
        ->and($dispatched[0]->code)->toBe('system_alert')
        ->and($dispatched[0]->context['category'])->toBe('delegation_dns_write')
        ->and($dispatched[0]->context['details']['proxy_domain'])->toBe('proxy.example.com')
        ->and($dispatched[0]->context['details']['reason'])->toBe('Cloudflare DNS 鉴权失败（HTTP 403）');

    // 第 3 次连续失败：24h 固定指纹去重，不重复发
    expect($service->setTxtByLabel('proxy.example.com', 'label', ['v1']))->toBeFalse();
    expect($dispatched)->toHaveCount(1);

    // 写入恢复成功：清零计数 + 清去重键
    expect($service->setTxtByLabel('proxy.example.com', 'label', ['v1']))->toBeTrue();

    // 恢复后再次连续失败 2 次：重新触发告警，且不泄露原始凭据
    expect($service->setTxtByLabel('proxy.example.com', 'label', ['v1']))->toBeFalse();
    expect($dispatched)->toHaveCount(1);
    expect($service->setTxtByLabel('proxy.example.com', 'label', ['v1']))->toBeFalse();
    expect($dispatched)->toHaveCount(2)
        ->and(json_encode($dispatched[1]->context, JSON_THROW_ON_ERROR))->not->toContain('never-log-api-token');
});
