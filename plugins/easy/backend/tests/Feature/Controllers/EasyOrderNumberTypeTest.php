<?php

use App\Models\Cert;
use App\Models\Fund;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\UserLevelSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Plugins\Easy\Models\Agiso;
use Tests\TestCase;
use Tests\Traits\ActsAsUser;

/**
 * 订单号与邮箱必须按字符串比较。
 *
 * JSON 里传数字时，MySQL 会把文本列转成数字再比：`E…` 兑换码等于 0，拼多多单号 `261201-…` 等于 261201，
 * 不知道完整订单号也能匹配到别人的订单。
 */
uses(TestCase::class, RefreshDatabase::class, ActsAsUser::class);

/**
 * 建一笔已兑换、已有证书订单的平台订单。
 *
 * @return array{0: User, 1: Agiso}
 */
function easyRedeemedOrder(string $tid, string $email): array
{
    $user = User::factory()->create(['email' => $email]);
    $product = Product::factory()->create(['ca' => 'digicert', 'total_max' => 1]);
    $order = Order::factory()->create(['user_id' => $user->id, 'product_id' => $product->id]);
    $cert = Cert::factory()->create(['order_id' => $order->id, 'status' => 'processing']);
    $order->update(['latest_cert_id' => $cert->id]);
    $agiso = Agiso::create([
        'tid' => $tid, 'pay_method' => 'taobao', 'product_code' => $product->code,
        'period' => 1, 'count' => 1, 'amount' => 10, 'price' => 10, 'recharged' => 1,
        'user_id' => $user->id, 'order_id' => $order->id,
    ]);

    return [$user, $agiso];
}

test('简易申请查询：订单号传数字 0 不能匹配到别人的兑换码订单', function () {
    easyRedeemedOrder('E5120001', 'victim@example.com');

    $this->postJson('/api/easy/check', ['tid' => 0, 'email' => 'victim@example.com'])
        ->assertOk()
        ->assertJson(['code' => 0, 'msg' => '订单与邮箱不匹配']);

    // 正确的订单号照常可查
    $this->postJson('/api/easy/check', ['tid' => 'E5120001', 'email' => 'victim@example.com'])
        ->assertOk()
        ->assertJson(['code' => 1]);
});

test('简易申请查询：纯数字订单号按数字传入时仍按原值匹配（兼容旧客户端）', function () {
    easyRedeemedOrder('1234567890123456789', 'buyer@example.com');

    $this->postJson('/api/easy/check', ['tid' => 1234567890123456789, 'email' => 'buyer@example.com'])
        ->assertOk()
        ->assertJson(['code' => 1]);
});

test('平台充值：订单号传数字不能匹配到当天别人的拼多多订单', function () {
    $agiso = Agiso::create([
        'tid' => '261201-1234567890', 'pay_method' => 'pinduoduo', 'product_code' => 'any',
        'period' => 1, 'count' => 1, 'amount' => 10, 'price' => 10, 'recharged' => 0,
    ]);
    $attacker = User::factory()->create();

    $this->actingAsUser($attacker)
        ->postJson('/api/fund/platform-recharge', ['tid' => 261201])
        ->assertOk()
        ->assertJson(['code' => 0, 'msg' => '未找到该订单信息']);

    $this->actingAsUser($attacker)
        ->postJson('/api/fund/platform-recharge', ['tid' => ['261201-1234567890']])
        ->assertOk()
        ->assertJson(['code' => 0, 'msg' => '订单号不能为空']);

    expect($agiso->fresh()->recharged)->toBe(0)
        ->and($attacker->fresh()->balance)->toEqual($attacker->balance);
});

// ==================== 申请失败时不改动账号 ====================

/**
 * 建一笔未兑换、产品支持简易申请的平台订单（实付金额大于 0，会走到充值一步）。
 */
function easyUnusedOrder(string $tid): Agiso
{
    $product = Product::factory()->create(['code' => 'easy_dv_'.strtolower($tid), 'validation_type' => 'dv']);

    return Agiso::create([
        'tid' => $tid, 'pay_method' => 'taobao', 'product_code' => $product->code,
        'period' => 1, 'count' => 1, 'amount' => 10, 'price' => 10, 'recharged' => 0,
    ]);
}

/**
 * 让申请在“建账号 / 提等级”之后的充值一步失败。
 *
 * 用普通异常而不是业务错误：业务错误分支会连续回滚两次，测试框架包在外层的事务也会被撤掉，
 * 看不出区别；普通异常只回滚申请自己的事务，和线上一致。
 */
function failEasyApplyAtFunding(): void
{
    Event::listen('eloquent.creating: '.Fund::class, function () {
        throw new RuntimeException('模拟充值一步失败');
    });
}

test('简易申请在充值一步失败：已有账号的等级不被提升', function () {
    $this->seed(UserLevelSeeder::class);
    $buyer = User::factory()->create(['email' => 'buyer@example.com', 'level_code' => 'standard']);
    $agiso = easyUnusedOrder('E5130001');
    failEasyApplyAtFunding();

    $response = $this->postJson('/api/easy/apply', [
        'tid' => 'E5130001',
        'email' => 'buyer@example.com',
        'domain' => 'example.com',
        'validation_method' => 'txt',
    ]);

    expect($response->json('code'))->not->toBe(1)
        ->and($buyer->fresh()->level_code)->toBe('standard')
        ->and($agiso->fresh()->recharged)->toBe(0);
});

test('简易申请在充值一步失败：不会留下新建的账号', function () {
    $this->seed(UserLevelSeeder::class);
    easyUnusedOrder('E5130002');
    failEasyApplyAtFunding();

    $response = $this->postJson('/api/easy/apply', [
        'tid' => 'E5130002',
        'email' => 'newbuyer@example.com',
        'domain' => 'example.com',
        'validation_method' => 'txt',
    ]);

    expect($response->json('code'))->not->toBe(1)
        ->and(User::where('email', 'newbuyer@example.com')->exists())->toBeFalse();
});
