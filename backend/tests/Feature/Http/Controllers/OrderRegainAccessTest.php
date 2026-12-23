<?php

declare(strict_types=1);

use App\Models\ApiToken;
use App\Models\Cert;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Order\Api\Api;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Tests\Traits\ActsAsAdmin;
use Tests\Traits\ActsAsUser;
use Tests\Traits\CreatesTestData;
use Tymon\JWTAuth\Facades\JWTAuth;
use Tymon\JWTAuth\JWT;

uses(ActsAsAdmin::class, ActsAsUser::class, CreatesTestData::class);

beforeEach(function () {
    Cache::store('runtime')->flush();
});

afterEach(function () {
    Mockery::close();
});

function createCertumSigningOrder(User $user, string $productType, array $certOverrides = [], array $productOverrides = []): array
{
    $product = Product::factory()->create(array_merge([
        'ca' => 'certum',
        'source' => 'default',
        'product_type' => $productType,
    ], $productOverrides));
    $order = Order::create([
        'user_id' => $user->id,
        'product_id' => $product->id,
        'brand' => $product->brand ?? 'certum',
        'period' => 12,
        'amount' => '100.00',
        'period_from' => now(),
        'period_till' => now()->addYear(),
    ]);
    $cert = Cert::create(array_merge([
        'order_id' => $order->id,
        'action' => 'new',
        'channel' => 'api',
        'status' => 'active',
        'common_name' => 'Test Org',
        'alternative_names' => 'Test Org',
        'api_id' => 'UP-'.$order->id,
        'serial_number' => '395BEE4D90020E48',
    ], $certOverrides));
    $order->update(['latest_cert_id' => $cert->id]);
    $order->refresh();

    return compact('product', 'order', 'cert');
}

function resetAuthContext(object $test): void
{
    JWTAuth::unsetToken();
    app(JWT::class)->unsetToken();
    Auth::forgetGuards();
    Order::clearBootedModels();
    $test->flushHeaders();
}

test('Admin、User 与 V2 发送重新激活邮件支持 Certum 代码签名和文档签名，并共享 10 分钟限流', function () {
    $owner = $this->createTestUser();
    $v2Token = ApiToken::createToken($owner->id);
    $codesign = createCertumSigningOrder($owner, Product::TYPE_CODESIGN);
    $docsign = createCertumSigningOrder($owner, Product::TYPE_DOCSIGN, [], ['ca' => 'Certum']);

    $mockApi = Mockery::mock(Api::class);
    $mockApi->shouldReceive('regainAccess')->once()->with($codesign['order']->id)->andReturn(['code' => 1, 'msg' => '重发申请已受理，SimplySign 激活邮件将在 30 分钟内发送，请留意注册邮箱。', 'data' => ['request_id' => '15', 'status' => 'pending']]);
    $mockApi->shouldReceive('regainAccess')->once()->with($docsign['order']->id)->andReturn(['code' => 1]);
    app()->instance(Api::class, $mockApi);

    // 1. Admin 对代码签名提交申请成功
    $this->actingAsAdmin()
        ->postJson("/api/admin/order/regain-access/{$codesign['order']->id}")
        ->assertOk()
        ->assertJson(['code' => 1, 'msg' => '重发申请已受理，SimplySign 激活邮件将在 30 分钟内发送，请留意注册邮箱。']);

    // 2. 10 分钟内 User 与 V2 对同一订单均被共享限流拦截（不触发上游调用）
    resetAuthContext($this);
    $this->actingAsUser($owner)
        ->postJson("/api/order/regain-access/{$codesign['order']->id}")
        ->assertOk()
        ->assertJson(['code' => 0])
        ->assertJsonPath('msg', fn (string $msg) => str_contains($msg, '请勿重复申请'));

    resetAuthContext($this);
    $this->withHeaders(['Authorization' => 'Bearer '.$v2Token])
        ->postJson('/api/v2/regain-access', ['order_id' => $codesign['order']->id])
        ->assertOk()
        ->assertJson(['code' => 0])
        ->assertJsonPath('msg', fn (string $msg) => str_contains($msg, '请勿重复申请'));

    // 3. User 对文档签名提交申请成功
    resetAuthContext($this);
    $this->actingAsUser($owner)
        ->postJson("/api/order/regain-access/{$docsign['order']->id}")
        ->assertOk()
        ->assertJson(['code' => 1, 'msg' => '重发申请已受理，SimplySign 激活邮件将在 30 分钟内发送，请留意注册邮箱。']);

    // 4. 释放冷却后 V2 可再次申请
    Cache::store('runtime')->forget('regainAccess_'.md5((string) json_encode([$codesign['order']->id])));
    $mockApi->shouldReceive('regainAccess')->once()->with($codesign['order']->id)->andReturn(['code' => 1]);

    resetAuthContext($this);
    $this->withHeaders(['Authorization' => 'Bearer '.$v2Token])
        ->postJson('/api/v2/regain-access', ['order_id' => $codesign['order']->id])
        ->assertOk()
        ->assertJson(['code' => 1, 'msg' => '重发申请已受理，SimplySign 激活邮件将在 30 分钟内发送，请留意注册邮箱。']);
});

test('上游明确失败时不消耗 10 分钟冷却，可立即重试', function () {
    $owner = $this->createTestUser();
    $order = createCertumSigningOrder($owner, Product::TYPE_DOCSIGN)['order'];

    $mockApi = Mockery::mock(Api::class);
    $mockApi->shouldReceive('regainAccess')
        ->twice()
        ->with($order->id)
        ->andReturn(
            ['code' => 0, 'msg' => '上游临时拒绝'],
            ['code' => 1],
        );
    app()->instance(Api::class, $mockApi);

    $this->actingAsAdmin()
        ->postJson("/api/admin/order/regain-access/{$order->id}")
        ->assertOk()
        ->assertJson(['code' => 0, 'msg' => '上游临时拒绝']);

    $this->actingAsAdmin()
        ->postJson("/api/admin/order/regain-access/{$order->id}")
        ->assertOk()
        ->assertJson(['code' => 1]);
});

test('上游调用抛异常时释放 10 分钟冷却，可立即重试', function () {
    $owner = $this->createTestUser();
    $order = createCertumSigningOrder($owner, Product::TYPE_CODESIGN)['order'];

    $mockApi = Mockery::mock(Api::class);
    $mockApi->shouldReceive('regainAccess')
        ->once()
        ->with($order->id)
        ->andThrow(new RuntimeException('upstream crashed'));
    $mockApi->shouldReceive('regainAccess')
        ->once()
        ->with($order->id)
        ->andReturn(['code' => 1]);
    app()->instance(Api::class, $mockApi);

    $this->actingAsAdmin()
        ->postJson("/api/admin/order/regain-access/{$order->id}")
        ->assertStatus(400)
        ->assertJson(['code' => 0]);

    $this->actingAsAdmin()
        ->postJson("/api/admin/order/regain-access/{$order->id}")
        ->assertOk()
        ->assertJson(['code' => 1]);
});

test('上游失败缺少 msg 时回落默认文案，且仅 debug 模式返回 errors', function () {
    $owner = $this->createTestUser();
    $order = createCertumSigningOrder($owner, Product::TYPE_DOCSIGN)['order'];

    $mockApi = Mockery::mock(Api::class);
    $mockApi->shouldReceive('regainAccess')
        ->twice()
        ->with($order->id)
        ->andReturn(['code' => 0, 'errors' => ['detail' => 'raw']]);
    app()->instance(Api::class, $mockApi);

    config(['app.debug' => false]);
    $nonDebug = $this->actingAsAdmin()
        ->postJson("/api/admin/order/regain-access/{$order->id}")
        ->assertOk()
        ->assertJson(['code' => 0, 'msg' => '重发申请提交失败，请稍后再试。']);
    expect($nonDebug->json('errors'))->toBeNull();

    config(['app.debug' => true]);
    $this->actingAsAdmin()
        ->postJson("/api/admin/order/regain-access/{$order->id}")
        ->assertOk()
        ->assertJson(['code' => 0, 'msg' => '重发申请提交失败，请稍后再试。', 'errors' => ['detail' => 'raw']]);
});

test('上游发送结果未知（delivery_unknown）时保留 10 分钟冷却防重复发信', function () {
    $owner = $this->createTestUser();
    $order = createCertumSigningOrder($owner, Product::TYPE_CODESIGN)['order'];

    $mockApi = Mockery::mock(Api::class);
    $mockApi->shouldReceive('regainAccess')
        ->once()
        ->with($order->id)
        ->andReturn(['code' => 0, 'msg' => '上游连接超时，请稍后重试', 'delivery_unknown' => true]);
    app()->instance(Api::class, $mockApi);

    $this->actingAsAdmin()
        ->postJson("/api/admin/order/regain-access/{$order->id}")
        ->assertOk()
        ->assertJson(['code' => 0, 'msg' => '暂时无法确认重发申请是否已受理，请先查收邮件，勿重复申请。']);

    $second = $this->actingAsAdmin()
        ->postJson("/api/admin/order/regain-access/{$order->id}")
        ->assertOk()
        ->assertJson(['code' => 0]);

    expect($second->json('msg'))->toContain('请勿重复申请');
});

test('V2 保留上游超时提示，供下游 Manager 识别受理结果未知', function () {
    $owner = $this->createTestUser();
    $order = createCertumSigningOrder($owner, Product::TYPE_CODESIGN)['order'];
    $mockApi = Mockery::mock(Api::class);
    $mockApi->shouldReceive('regainAccess')->once()->with($order->id)
        ->andReturn(['code' => 0, 'msg' => '上游连接超时，请稍后重试', 'delivery_unknown' => true]);
    app()->instance(Api::class, $mockApi);

    $this->withHeaders(['Authorization' => 'Bearer '.ApiToken::createToken($owner->id)])
        ->postJson('/api/v2/regain-access', ['order_id' => $order->id])
        ->assertOk()
        ->assertJson(['code' => 0, 'msg' => '上游连接超时，请稍后重试']);

    resetAuthContext($this);
    $this->actingAsUser($owner)
        ->postJson("/api/order/regain-access/{$order->id}")
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('msg', fn (string $msg) => str_contains($msg, '请勿重复申请'));
});

test('拒绝非 Certum、SSL/SMIME、非 active 及缺少 api_id 的订单', function () {
    $owner = $this->createTestUser();

    $nonCertum = createCertumSigningOrder($owner, Product::TYPE_CODESIGN, [], ['ca' => 'sectigo'])['order'];
    $ssl = createCertumSigningOrder($owner, Product::TYPE_SSL)['order'];
    $smime = createCertumSigningOrder($owner, Product::TYPE_SMIME)['order'];
    $processing = createCertumSigningOrder($owner, Product::TYPE_DOCSIGN, ['status' => 'processing'])['order'];
    $missingApiId = createCertumSigningOrder($owner, Product::TYPE_CODESIGN, ['api_id' => null])['order'];

    $mockApi = Mockery::mock(Api::class);
    $mockApi->shouldNotReceive('regainAccess');
    app()->instance(Api::class, $mockApi);

    foreach ([$nonCertum, $ssl, $smime, $processing, $missingApiId] as $order) {
        $this->actingAsAdmin()
            ->postJson("/api/admin/order/regain-access/{$order->id}")
            ->assertOk()
            ->assertJson(['code' => 0]);
    }
});

test('未认证请求无法调用 Admin、User 与 V2 重发激活邮件接口', function () {
    $owner = $this->createTestUser();
    $order = createCertumSigningOrder($owner, Product::TYPE_CODESIGN)['order'];

    $mockApi = Mockery::mock(Api::class);
    $mockApi->shouldNotReceive('regainAccess');
    app()->instance(Api::class, $mockApi);

    $this->postJson("/api/admin/order/regain-access/{$order->id}")
        ->assertStatus(401);
    $this->postJson("/api/order/regain-access/{$order->id}")
        ->assertStatus(401);
    $this->postJson('/api/v2/regain-access', ['order_id' => $order->id])
        ->assertOk()
        ->assertJson(['code' => 0, 'msg' => 'Unauthorized']);
});

test('User 端与 V2 端隔离其他用户订单', function () {
    $owner = $this->createTestUser();
    $other = $this->createTestUser();
    $otherV2Token = ApiToken::createToken($other->id);
    $order = createCertumSigningOrder($owner, Product::TYPE_CODESIGN)['order'];

    $mockApi = Mockery::mock(Api::class);
    $mockApi->shouldNotReceive('regainAccess');
    app()->instance(Api::class, $mockApi);

    $this->actingAsUser($other)
        ->postJson("/api/order/regain-access/{$order->id}")
        ->assertOk()
        ->assertJson(['code' => 0]);

    resetAuthContext($this);
    $this->withHeaders(['Authorization' => 'Bearer '.$otherV2Token])
        ->postJson('/api/v2/regain-access', ['order_id' => $order->id])
        ->assertOk()
        ->assertJson(['code' => 0, 'msg' => 'Order not found']);
});

test('V2 缺失 order_id 返回校验错误', function () {
    $owner = $this->createTestUser();
    $ownerV2Token = ApiToken::createToken($owner->id);

    $mockApi = Mockery::mock(Api::class);
    $mockApi->shouldNotReceive('regainAccess');
    app()->instance(Api::class, $mockApi);

    $this->withHeaders(['Authorization' => 'Bearer '.$ownerV2Token])
        ->postJson('/api/v2/regain-access', [])
        ->assertOk()
        ->assertJson(['code' => 0, 'msg' => 'order_id is required']);
});
