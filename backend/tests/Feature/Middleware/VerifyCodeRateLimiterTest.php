<?php

use App\Exceptions\ApiResponseException;
use App\Http\Middleware\VerifyCodeRateLimiter;
use App\Models\Setting;
use App\Models\SettingGroup;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Tymon\JWTAuth\Facades\JWTAuth;
use Tymon\JWTAuth\JWT;

beforeEach(function () {
    Cache::flush();
    RateLimiter::clear('verify_code_rl:reset-password:email:victim@example.com');
    RateLimiter::clear('verify_code_rl:reset-password:ip:127.0.0.1');
});

test('VerifyCodeRateLimiter 正常请求透传', function () {
    $middleware = new VerifyCodeRateLimiter;
    $request = Request::create('/api/reset-password', 'POST', ['email' => 'victim@example.com']);

    $response = $middleware->handle($request, function () {
        return new JsonResponse(['code' => 1]);
    }, 'reset-password');

    expect($response->getData(true)['code'])->toBe(1);
});

test('VerifyCodeRateLimiter email 维度超限被拦截', function () {
    config()->set('auth.verify_code_rate_limiter.default', [
        'email_max' => 3,
        'email_decay' => 10,
        'ip_max' => 1000,
        'ip_decay' => 10,
    ]);

    $middleware = new VerifyCodeRateLimiter;

    // 前 3 次放行
    for ($i = 0; $i < 3; $i++) {
        $request = Request::create('/api/reset-password', 'POST', ['email' => 'victim@example.com']);
        $middleware->handle($request, fn () => new JsonResponse(['code' => 0]), 'reset-password');
    }

    // 第 4 次（email 维度）被拦截
    $request = Request::create('/api/reset-password', 'POST', ['email' => 'victim@example.com']);
    $middleware->handle($request, fn () => new JsonResponse(['code' => 0]), 'reset-password');
})->throws(ApiResponseException::class);

test('VerifyCodeRateLimiter 不同 email 计数互不影响', function () {
    config()->set('auth.verify_code_rate_limiter.default', [
        'email_max' => 2,
        'email_decay' => 10,
        'ip_max' => 1000,
        'ip_decay' => 10,
    ]);

    $middleware = new VerifyCodeRateLimiter;

    // email A 打满
    for ($i = 0; $i < 2; $i++) {
        $request = Request::create('/api/reset-password', 'POST', ['email' => 'a@example.com']);
        $middleware->handle($request, fn () => new JsonResponse(['code' => 0]), 'reset-password');
    }

    // email B 不受影响
    $request = Request::create('/api/reset-password', 'POST', ['email' => 'b@example.com']);
    $response = $middleware->handle($request, fn () => new JsonResponse(['code' => 1]), 'reset-password');

    expect($response->getData(true)['code'])->toBe(1);
});

test('VerifyCodeRateLimiter IP 维度兜底（无 email 时）', function () {
    config()->set('auth.verify_code_rate_limiter.default', [
        'email_max' => 1000,
        'email_decay' => 10,
        'ip_max' => 2,
        'ip_decay' => 10,
    ]);

    $middleware = new VerifyCodeRateLimiter;

    // 不传 email，仅靠 IP 维度限流
    for ($i = 0; $i < 2; $i++) {
        $request = Request::create('/api/send-email-code', 'POST');
        $middleware->handle($request, fn () => new JsonResponse(['code' => 1]), 'send-email-code');
    }

    $request = Request::create('/api/send-email-code', 'POST');
    $middleware->handle($request, fn () => new JsonResponse(['code' => 1]), 'send-email-code');
})->throws(ApiResponseException::class);

test('VerifyCodeRateLimiter email 大小写归一化', function () {
    config()->set('auth.verify_code_rate_limiter.default', [
        'email_max' => 1,
        'email_decay' => 10,
        'ip_max' => 1000,
        'ip_decay' => 10,
    ]);

    $middleware = new VerifyCodeRateLimiter;

    // 小写打满 1 次
    $request = Request::create('/api/reset-password', 'POST', ['email' => 'victim@example.com']);
    $middleware->handle($request, fn () => new JsonResponse(['code' => 0]), 'reset-password');

    // 大写视为同一 key，应被拦截
    $request = Request::create('/api/reset-password', 'POST', ['email' => 'VICTIM@EXAMPLE.COM']);
    $middleware->handle($request, fn () => new JsonResponse(['code' => 0]), 'reset-password');
})->throws(ApiResponseException::class);

// ==========================================
// send-sms-code：已登录账号的发送总量
// ==========================================

/**
 * 写入空的短信网关设置：放行的请求在“模板未配置”处结束，不会真的外发。
 */
function seedBlankSmsGateway(): void
{
    $group = SettingGroup::factory()->create(['name' => 'sms']);
    Setting::factory()->create(['group_id' => $group->id, 'key' => 'gateway', 'value' => '', 'type' => 'string']);
}

/**
 * 以指定会员身份请求发送短信验证码，返回是否被限流拦下。
 *
 * 放行后的业务结果是发送失败（网关未配置）；这里只关心限流有没有拦。
 */
function smsRequestThrottled($test, User $user, string $mobile): bool
{
    // 同一测试内多次请求共用应用实例，JWT 与守卫会记住上一个用户；清掉后按本次令牌认证，与真实的独立请求一致
    JWTAuth::unsetToken();
    app(JWT::class)->unsetToken();
    Auth::forgetGuards();
    $test->flushHeaders();
    $token = JWTAuth::claims(['guard' => 'user'])->fromUser($user);
    $response = $test->withHeaders(['Authorization' => "Bearer $token"])
        ->postJson('/api/send-sms-code', ['mobile' => $mobile, 'type' => 'bind'])
        ->assertOk();

    return str_starts_with((string) $response->json('msg'), '操作过于频繁');
}

test('send-sms-code 同一账号轮换号码，超过账号上限后被拦截，其他账号不受影响', function () {
    config()->set('auth.verify_code_rate_limiter.actions.send-sms-code', ['user_max' => 3, 'user_decay' => 10]);
    seedBlankSmsGateway();
    $attacker = User::factory()->create();

    // 每次换一个号码：单号码冷却挡不住，账号维度要挡住
    foreach (['13800000001', '13800000002', '13800000003'] as $mobile) {
        expect(smsRequestThrottled($this, $attacker, $mobile))->toBeFalse();
    }
    expect(smsRequestThrottled($this, $attacker, '13800000004'))->toBeTrue();

    // 同一 IP 下的另一个账号照常处理
    expect(smsRequestThrottled($this, User::factory()->create(), '13800000005'))->toBeFalse();
});

test('send-sms-code 同一 IP 的发送总量受 IP 上限约束', function () {
    config()->set('auth.verify_code_rate_limiter.default.ip_max', 2);
    seedBlankSmsGateway();

    expect(smsRequestThrottled($this, User::factory()->create(), '13800000011'))->toBeFalse()
        ->and(smsRequestThrottled($this, User::factory()->create(), '13800000012'))->toBeFalse()
        ->and(smsRequestThrottled($this, User::factory()->create(), '13800000013'))->toBeTrue();
});

test('VerifyCodeRateLimiter 未配置 user_max 的 action 不按账号计数', function () {
    $user = User::factory()->create();
    Auth::guard('user')->setUser($user);
    $middleware = new VerifyCodeRateLimiter;

    $request = Request::create('/api/send-email-code', 'POST', ['email' => 'a@example.com']);
    $middleware->handle($request, fn () => new JsonResponse(['code' => 1]), 'send-email-code');

    expect((int) RateLimiter::attempts('verify_code_rl:send-email-code:user:'.$user->id))->toBe(0);
});
