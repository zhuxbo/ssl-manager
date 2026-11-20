<?php

use App\Exceptions\ApiResponseException;
use App\Models\CnameDelegation;
use App\Services\Order\Action;
use App\Services\Order\Api\Api;
use Tests\Traits\CreatesTestData;

uses(CreatesTestData::class);

beforeEach(function () {
    $this->configureTestDelegationProxyDomain();
});

test('多域名同步按最新 SAN 绑定新挑战，保留已有冻结目标并隔离清单外域名', function () {
    $user = $this->createTestUser();
    // 产品现已换 CA，这张证书的验证仍冻结在 Certum。
    $order = $this->createTestOrder($user, $this->createTestProduct(['ca' => 'sectigo', 'total_max' => 4]));
    $existing = $this->createTestDelegation($user, ['zone' => 'api.example.com', 'prefix' => '_certum']);
    $historicTarget = $existing->label.'.previous-proxy.example.net';
    $cert = $this->createTestCert($order, [
        'status' => 'processing', 'api_id' => 'delegated-old-ca',
        'common_name' => 'api.example.com', 'alternative_names' => 'api.example.com',
        'dcv' => ['method' => 'txt', 'is_delegate' => true, 'ca' => 'certum'],
        'validation' => [[
            'domain' => 'API.EXAMPLE.COM.', 'method' => 'txt', 'host' => '_certum.api',
            'value' => 'StableToken', 'is_delegate' => true, 'delegation_id' => $existing->id,
            'delegation_zone' => $existing->zone, 'delegation_target' => $historicTarget,
            'auto_txt_written' => true,
        ]],
    ]);
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('get')->once()->with($order->id)->andReturn(['code' => 1, 'data' => [
        'status' => 'processing', 'alternative_names' => 'api.example.com,www.example.com',
        'dcv' => ['method' => 'TXT'],
        'validation' => [
            ['domain' => 'api.example.com', 'host' => '_CERTUM.API.EXAMPLE.COM.', 'value' => 'StableToken'],
            ['domain' => 'www.example.com', 'host' => '_certum.www.example.com', 'value' => 'NewToken'],
            ['domain' => 'outside.example.com', 'host' => '_certum.outside', 'value' => 'OtherToken',
                'delegation_id' => $existing->id, 'delegation_target' => $historicTarget, 'auto_txt_written' => true],
        ],
    ]]);
    app()->instance(Api::class, $api);

    app(Action::class)->sync($order->id, true);

    $cert->refresh();
    $rows = collect($cert->validation)->keyBy('domain');
    expect($cert->dcv)->toMatchArray(['method' => 'TXT', 'is_delegate' => true, 'ca' => 'certum'])
        ->and($rows['api.example.com'])->toMatchArray([
            'delegation_id' => $existing->id, 'delegation_zone' => 'api.example.com',
            'delegation_target' => $historicTarget, 'value' => 'StableToken', 'auto_txt_written' => true,
        ])
        ->and($rows['www.example.com'])->toMatchArray([
            'is_delegate' => true, 'delegation_zone' => 'www.example.com', 'host' => '_certum.www', 'value' => 'NewToken',
        ])
        ->and($rows['www.example.com']['delegation_id'])->not->toBe($existing->id)
        ->and($rows['outside.example.com']['is_delegate'])->toBeFalse()
        ->and($rows['outside.example.com'])->not->toHaveKeys(['delegation_id', 'delegation_target', 'auto_txt_written']);
    $this->assertDatabaseHas('cname_delegations', [
        'id' => $rows['www.example.com']['delegation_id'], 'user_id' => $user->id,
        'zone' => 'www.example.com', 'prefix' => '_certum',
    ]);
    $this->assertDatabaseMissing('cname_delegations', ['user_id' => $user->id, 'zone' => 'outside.example.com']);
});

test('Certum 单域名提交以根域 TXT 补齐委托，并保留裸域原目标', function (string $reported) {
    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct(['ca' => 'certum', 'total_max' => 1]));
    $root = $this->createTestDelegation($user, ['zone' => 'example.com', 'prefix' => '_certum']);
    $historicTarget = $root->label.'.original.example.net';
    $cert = $this->createTestCert($order, [
        'status' => 'pending', 'amount' => '100.00',
        'common_name' => 'example.com', 'alternative_names' => 'example.com,www.example.com',
        'dcv' => ['method' => 'txt', 'is_delegate' => true],
        'validation' => [[
            'domain' => 'example.com', 'method' => 'txt', 'delegation_id' => $root->id,
            'delegation_zone' => 'example.com', 'delegation_target' => $historicTarget,
        ]],
    ]);
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('new')->once()->andReturn(['code' => 1, 'data' => [
        'api_id' => 'certum-new', 'dcv' => ['method' => 'TXT'],
        'validation' => [['domain' => $reported, 'method' => 'TXT', 'host' => '_certum', 'value' => 'SharedToken']],
    ]]);
    app()->instance(Api::class, $api);

    try {
        app(Action::class)->commit($order->id);
        test()->fail('提交应返回订单结果');
    } catch (ApiResponseException $e) {
        expect($e->getApiResponse()['code'])->toBe(1);
    }

    $cert->refresh();
    $rows = collect($cert->validation)->keyBy('domain');
    expect($cert->status)->toBe('processing')
        ->and($rows)->toHaveCount(2)
        ->and($rows['www.example.com'])->toMatchArray([
            'delegation_zone' => 'www.example.com', 'host' => '_certum.www', 'value' => 'SharedToken', 'delegation_valid' => false,
        ])
        ->and($rows['www.example.com']['delegation_id'])->not->toBe($root->id)
        ->and($rows['example.com'])->toMatchArray([
            'delegation_id' => $root->id, 'delegation_target' => $historicTarget, 'delegation_zone' => $root->zone,
            'host' => '_certum', 'value' => 'SharedToken',
        ]);
})->with(['example.com', 'www.example.com']);

test('单域名旧 SAN 主机切到根域写法仍保留冻结目标和写入状态', function (string $ca, string $prefix, string $zone, string $expectedHost, int $count) {
    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct(['ca' => 'sectigo', 'total_max' => 1]));
    $delegation = $this->createTestDelegation($user, ['zone' => $zone, 'prefix' => $prefix]);
    $frozen = $delegation->label.'.old.example.net';
    $cert = $this->createTestCert($order, [
        'status' => 'processing', 'api_id' => 'old-single-domain', 'common_name' => 'www.example.com',
        'alternative_names' => 'www.example.com', 'dcv' => ['method' => 'txt', 'is_delegate' => true, 'ca' => $ca],
        'validation' => [[
            'domain' => 'WWW.EXAMPLE.COM', 'host' => $prefix.'.www', 'value' => 'SameToken',
            'delegation_id' => $delegation->id, 'delegation_zone' => $zone, 'delegation_target' => $frozen,
            'auto_txt_written' => true,
        ]],
    ]);
    $api = Mockery::mock(Api::class);
    $api->shouldReceive('get')->once()->andReturn(['code' => 1, 'data' => [
        'status' => 'processing', 'dcv' => ['method' => 'txt'],
        'validation' => [['domain' => 'www.example.com', 'host' => $prefix.'.example.com.', 'value' => 'SameToken']],
    ]]);
    app()->instance(Api::class, $api);

    app(Action::class)->sync($order->id, true);

    $cert->refresh();
    expect($cert->validation)->toHaveCount($count)
        ->and($cert->validation[0])->toMatchArray([
            'delegation_id' => $delegation->id, 'delegation_zone' => $zone, 'delegation_target' => $frozen,
            'host' => $expectedHost, 'value' => 'SameToken', 'auto_txt_written' => true,
        ])
        ->and(CnameDelegation::where('user_id', $user->id)->count())->toBe($count);
})->with([
    ['digicert', '_dnsauth', 'example.com', '_dnsauth', 1],
    ['certum', '_certum', 'www.example.com', '_certum.www', 2],
]);
