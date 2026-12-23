<?php

use App\Models\Cert;
use App\Models\CnameDelegation;
use App\Models\DomainValidationRecord;
use App\Models\Order;
use App\Models\Product;
use App\Models\Task;
use App\Models\User;
use App\Services\Order\Api\Api;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Plugins\Easy\Models\Agiso;
use Tests\TestCase;
use Tests\Traits\CreatesTestData;

uses(TestCase::class, CreatesTestData::class, RefreshDatabase::class);

function easyDnsOrder(string $ca, int $totalMax): array
{
    $user = User::factory()->create();
    $product = Product::factory()->create(['ca' => $ca, 'total_max' => $totalMax]);
    $order = Order::factory()->create(['user_id' => $user->id, 'product_id' => $product->id]);
    $cert = Cert::factory()->create(['order_id' => $order->id, 'status' => 'processing']);
    $order->update(['latest_cert_id' => $cert->id]);
    $agiso = Agiso::create([
        'tid' => 'DNS123', 'pay_method' => 'taobao', 'product_code' => $product->code,
        'period' => 1, 'count' => 1, 'amount' => 10, 'price' => 10, 'recharged' => 1,
        'user_id' => $user->id, 'order_id' => $order->id,
    ]);

    return [$cert, ['tid' => $agiso->tid, 'email' => $user->email], $user];
}

test('简易申请返回绑定到订单产品和冻结目标的全部 DNS 记录', function () {
    [$cert, $params, $user] = easyDnsOrder('digicert', 1);
    $bound = CnameDelegation::create([
        'user_id' => $user->id, 'zone' => 'example.com', 'prefix' => '_certum',
        'label' => md5('example.com'), 'proxy_domain' => 'current.test',
    ]);
    $items = [];
    foreach (['example.com', 'www.example.com'] as $index => $domain) {
        $items[] = [
            'domain' => $domain, 'method' => 'txt', 'value' => "Token$index",
            'delegation_id' => $bound->id, 'delegation_zone' => $bound->zone,
            'delegation_target' => "$bound->label.frozen.test",
        ];
    }
    $cert->update([
        'status' => 'processing', 'alternative_names' => 'example.com,www.example.com',
        'dcv' => ['method' => 'txt', 'ca' => 'certum', 'is_delegate' => true],
        'validation' => $items,
    ]);
    $check = fn () => $this->postJson('/api/easy/check', $params)
        ->assertOk()->assertJsonPath('code', 1)->json('data.dns_records');

    $records = $check();
    expect(array_column($records, 'host'))->toBe(['_certum', '_certum'])
        ->and(array_column($records, 'value'))->toBe(['Token0', 'Token1'])
        ->and(array_column($records, 'delegation_target'))->toBe(array_column($items, 'delegation_target'));

    $items[1]['delegation_zone'] = 'www.example.com';
    $cert->update(['validation' => $items]);
    expect($check()[1]['delegation_target'])->toBe('');
    $cert->update(['validation' => [$items[0]]]);
    $missing = $check()[1];
    expect($missing['owner'])->toBe('_certum.example.com')
        ->and($missing['delegation_target'])->toBe('')
        ->and($missing['value'])->toBe('');

    $cert->update(['alternative_names' => 'example.com', 'validation' => $items]);
    expect(array_column($check(), 'owner'))->toBe(['_certum.example.com']);
});

test('简易申请统一计算普通 DNS 主机并保留逐域验证值', function (string $ca, int $max, string $method, array $expected) {
    [$cert, $params] = easyDnsOrder($ca, $max);
    $prefix = $ca === 'certum' ? '_certum' : '_token';
    $cert->update([
        'status' => 'processing', 'alternative_names' => 'example.com,www.example.com',
        'dcv' => ['method' => $method, 'dns' => ['host' => $prefix, 'value' => 'old']],
        'validation' => [
            ['domain' => 'example.com', 'method' => $method, 'value' => 'a'],
            ['domain' => 'www.example.com', 'method' => $method, 'host' => $prefix.'.www', 'value' => 'b'],
        ],
    ]);
    $records = $this->postJson('/api/easy/check', $params)
        ->assertOk()->assertJsonPath('code', 1)->json('data.dns_records');
    expect(array_column($records, 'owner'))->toBe($expected)
        ->and(array_column($records, 'value'))->toBe(['a', 'b'])
        ->and(array_column($records, 'direct_txt'))->toBe([false, false]);
})->with([
    ['sectigo', 1, 'cname', ['_token.example.com', '_token.example.com']],
    ['sectigo', 5, 'cname', ['_token.example.com', '_token.example.com']],
    ['certum', 1, 'txt', ['_certum.example.com', '_certum.example.com']],
    ['certum', 1, 'cname', ['_certum.example.com', '_certum.example.com']],
    ['certum', 5, 'txt', ['_certum.example.com', '_certum.example.com']],
]);

test('简易申请尚无逐域快照时按唯一主机展示直接验证模板', function (int $max) {
    [$cert, $params] = easyDnsOrder('digicert', $max);
    $cert->update([
        'alternative_names' => 'api.example.co.uk,www.example.co.uk',
        'dcv' => ['method' => 'txt', 'dns' => ['host' => '_dnsauth', 'value' => 'Initial']],
        'validation' => [],
    ]);
    $records = $this->postJson('/api/easy/check', $params)->assertOk()->json('data.dns_records');
    expect(array_column($records, 'owner'))->toBe(['_dnsauth.example.co.uk'])
        ->and(array_column($records, 'value'))->toBe(['Initial']);
})->with([1, 5]);

test('简易申请普通子域仅委托保留子域主机', function (bool $delegate, string $domain, string $zone, string $host) {
    [$cert, $params, $user] = easyDnsOrder('sectigo', 1);
    $bound = CnameDelegation::create([
        'user_id' => $user->id, 'zone' => $zone, 'prefix' => '_pki-validation',
        'label' => md5($zone), 'proxy_domain' => 'current.test',
    ]);
    $cert->update([
        'status' => 'processing', 'alternative_names' => $domain,
        'dcv' => ['method' => 'txt', 'ca' => 'sectigo', 'is_delegate' => $delegate, 'dns' => ['host' => '_pki-validation']],
        'validation' => [[
            'domain' => $domain, 'method' => 'txt', 'host' => '_pki-validation', 'value' => 'Tok',
            'delegation_id' => $bound->id, 'delegation_zone' => $zone,
            'delegation_target' => "$bound->label.frozen.test",
        ]],
    ]);
    $records = $this->postJson('/api/easy/check', $params)->assertOk()->json('data.dns_records');
    expect($records)->toHaveCount(1)
        ->and($records[0]['owner'])->toBe($delegate ? '_pki-validation.'.$zone : '_pki-validation.example.com')
        ->and($records[0]['host'])->toBe($delegate ? $host : '_pki-validation')
        ->and($records[0]['delegation_target'])->toBe($delegate ? "$bound->label.frozen.test" : '');
})->with([true, false])->with([
    ['app.example.com', 'app.example.com', '_pki-validation.app'],
    ['www.app.example.com', 'www.app.example.com', '_pki-validation.www.app'],
    ['*.app.example.com', 'app.example.com', '_pki-validation.app'],
]);

test('多域根和通配符虽然主机相同，缺少其中一个 SAN 不能借用另一条挑战', function (bool $delegate) {
    [$cert, $params] = easyDnsOrder('certum', 5);
    $cert->update([
        'alternative_names' => '*.example.com,example.com',
        'dcv' => ['method' => 'txt', 'is_delegate' => $delegate, 'dns' => ['value' => 'wildcard-token']],
        'validation' => [['domain' => '*.example.com', 'method' => 'txt', 'value' => 'wildcard-token']],
    ]);
    $records = $this->postJson('/api/easy/check', $params)->assertOk()->json('data.dns_records');
    expect(array_column($records, 'domain'))->toBe(['*.example.com', 'example.com'])
        ->and(array_column($records, 'owner'))->toBe(['_certum.example.com', '_certum.example.com'])
        ->and(array_column($records, 'value'))->toBe(['wildcard-token', '']);
})->with([true, false]);

test('简易申请手动点击重新验证会清除委托 TXT 已写标记并重置验证退避', function () {
    Queue::fake();
    $this->configureTestDelegationProxyDomain('current.test');

    $api = Mockery::mock(Api::class);
    $api->shouldReceive('revalidate')->once()->andReturn(['code' => 1]);
    app()->instance(Api::class, $api);

    [$cert, $params, $user] = easyDnsOrder('sectigo', 1);
    $cert->update(['api_id' => 'upstream-order-1']);
    $bound = CnameDelegation::create([
        'user_id' => $user->id, 'zone' => 'example.com', 'prefix' => '_pki-validation',
        'label' => md5('example.com'), 'proxy_domain' => 'current.test',
    ]);
    $cert->update([
        'status' => 'processing',
        'alternative_names' => 'example.com',
        'dcv' => ['method' => 'TXT', 'ca' => 'sectigo', 'is_delegate' => true],
        'validation' => [[
            'domain' => 'example.com', 'method' => 'txt', 'host' => '_pki-validation', 'value' => 'Tok',
            'delegation_id' => $bound->id, 'delegation_zone' => 'example.com',
            'delegation_target' => "$bound->label.current.test",
            'auto_txt_written' => true, 'auto_txt_written_at' => '2026-01-01 00:00:00',
        ]],
    ]);
    DomainValidationRecord::create([
        'order_id' => $cert->order_id,
        'last_check_at' => now()->subHour(),
        'next_check_at' => now()->addHours(6),
    ]);

    $this->postJson('/api/easy/revalidate', $params)->assertOk()->assertJsonPath('code', 1);

    expect(DomainValidationRecord::where('order_id', $cert->order_id)->exists())->toBeFalse()
        ->and($cert->fresh()->validation[0])->not->toHaveKey('auto_txt_written')
        ->and(Task::where('order_id', $cert->order_id)->orderBy('action')->pluck('action')->all())->toBe(['delegation', 'sync']);
});

test('简易申请保留唯一通配符别名的直接验证值', function (string $method) {
    [$cert, $params] = easyDnsOrder('digicert', 5);
    $cert->update([
        'alternative_names' => '*.api.example.com', 'dcv' => ['method' => $method],
        'validation' => [['domain' => 'API.example.com.', 'method' => $method, 'host' => '_token.api', 'value' => 'target.test']],
    ]);
    $this->postJson('/api/easy/check', $params)->assertOk()->assertJsonPath('code', 1)
        ->assertJsonPath('data.dns_records.0.domain', '*.api.example.com')
        ->assertJsonPath('data.dns_records.0.owner', '_token.example.com')
        ->assertJsonPath('data.dns_records.0.value', 'target.test');
})->with(['txt', 'cname']);
