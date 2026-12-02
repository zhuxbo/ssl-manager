<?php

use App\Exceptions\ApiResponseException;
use App\Http\Middleware\LoginRateLimiter;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Traits\ActsAsAdmin;

uses(ActsAsAdmin::class);

/**
 * 清理登录限流和锁定状态，避免缓存状态在测试间串扰。
 */
function clearLoginRateLimitState(string $key): void
{
    RateLimiter::clear($key);
    RateLimiter::clear($key.':lockout');
    Cache::store('runtime')->forget($key.'_locked');
}

beforeEach(function () {
    Cache::store('runtime')->flush();
});

// ==========================================
// 基础功能
// ==========================================

test('LoginRateLimiter 正常请求透传', function () {
    $middleware = new LoginRateLimiter;
    $request = Request::create('/api/admin/login', 'POST', ['account' => 'testuser', 'password' => 'pass']);

    $response = $middleware->handle($request, function () {
        return new JsonResponse(['code' => 1, 'data' => ['access_token' => 'xxx']]);
    }, 'admin');

    expect($response->getData(true)['code'])->toBe(1);
});

test('LoginRateLimiter 登录失败增加计数器', function () {
    $middleware = new LoginRateLimiter;
    $request = Request::create('/api/admin/login', 'POST', ['account' => 'testuser', 'password' => 'wrong']);

    $middleware->handle($request, function () {
        return new JsonResponse(['code' => 0, 'msg' => '密码错误']);
    }, 'admin');

    expect((int) RateLimiter::attempts('admin:testuser'))->toBe(1)
        ->and((int) RateLimiter::attempts('admin:testuser:lockout'))->toBe(1);
});

test('LoginRateLimiter 登录成功重置计数器', function () {
    $middleware = new LoginRateLimiter;

    for ($i = 0; $i < 3; $i++) {
        $request = Request::create('/api/admin/login', 'POST', ['account' => 'testuser', 'password' => 'wrong']);
        $middleware->handle($request, function () {
            return new JsonResponse(['code' => 0, 'msg' => '密码错误']);
        }, 'admin');
    }
    expect((int) RateLimiter::attempts('admin:testuser'))->toBe(3)
        ->and((int) RateLimiter::attempts('admin:testuser:lockout'))->toBe(3);

    $request = Request::create('/api/admin/login', 'POST', ['account' => 'testuser', 'password' => 'correct']);
    $middleware->handle($request, function () {
        return new JsonResponse(['code' => 1, 'data' => ['access_token' => 'xxx']]);
    }, 'admin');

    expect((int) RateLimiter::attempts('admin:testuser'))->toBe(0)
        ->and((int) RateLimiter::attempts('admin:testuser:lockout'))->toBe(0);
});

test('LoginRateLimiter 超过限制抛出异常', function () {
    $middleware = new LoginRateLimiter;

    for ($i = 0; $i < 5; $i++) {
        $request = Request::create('/api/admin/login', 'POST', ['account' => 'testuser', 'password' => 'wrong']);
        $middleware->handle($request, function () {
            return new JsonResponse(['code' => 0, 'msg' => '密码错误']);
        }, 'admin');
    }

    $request = Request::create('/api/admin/login', 'POST', ['account' => 'testuser', 'password' => 'try']);
    $middleware->handle($request, function () {
        return new JsonResponse(['code' => 1]);
    }, 'admin');
})->throws(ApiResponseException::class);

test('LoginRateLimiter 被锁定账号抛出异常', function () {
    Cache::store('runtime')->put('admin:testuser_locked', true, now()->addHours(24));

    $middleware = new LoginRateLimiter;
    $request = Request::create('/api/admin/login', 'POST', ['account' => 'testuser', 'password' => 'pass']);

    $middleware->handle($request, function () {
        return new JsonResponse(['code' => 1]);
    }, 'admin');
})->throws(ApiResponseException::class);

test('LoginRateLimiter 无 account 时使用 IP 作为 key', function () {
    $middleware = new LoginRateLimiter;
    $request = Request::create('/api/admin/login', 'POST');

    $middleware->handle($request, function () {
        return new JsonResponse(['code' => 0, 'msg' => '账号不能为空']);
    }, 'admin');

    expect((int) RateLimiter::attempts('admin:127.0.0.1'))->toBe(1);
});

// ==========================================
// 锁定机制
// ==========================================

test('LoginRateLimiter 跨窗口累计失败达到阈值后锁定账号', function () {
    $middleware = new LoginRateLimiter;
    $key = 'admin:lockoutuser';
    $lockoutKey = $key.':lockout';

    // 使用较小阈值方便测试：窗口 2 次, 锁定 4 次
    config()->set('auth.login_rate_limiter.default', [
        'max_attempts_per_window' => 2,
        'decay_minutes' => 10,
        'lockout_attempts' => 4,
        'lockout_minutes' => 60,
        'lockout_counter_decay_minutes' => 60,
    ]);

    // 第一轮：2 次真实失败，触发限流
    for ($i = 0; $i < 2; $i++) {
        $request = Request::create('/api/admin/login', 'POST', ['account' => 'lockoutuser', 'password' => 'wrong']);
        $middleware->handle($request, function () {
            return new JsonResponse(['code' => 0, 'msg' => '密码错误']);
        }, 'admin');
    }
    expect((int) RateLimiter::attempts($lockoutKey))->toBe(2)
        ->and(Cache::store('runtime')->has($key.'_locked'))->toBeFalse();

    // 模拟限流窗口过期（仅清除短期计数器，保留锁定计数器）
    RateLimiter::clear($key);

    // 第二轮：第 3 次真实失败，不应提前锁定
    $request = Request::create('/api/admin/login', 'POST', ['account' => 'lockoutuser', 'password' => 'wrong']);
    $middleware->handle($request, function () {
        return new JsonResponse(['code' => 0, 'msg' => '密码错误']);
    }, 'admin');
    expect((int) RateLimiter::attempts($lockoutKey))->toBe(3)
        ->and(Cache::store('runtime')->has($key.'_locked'))->toBeFalse();

    // 第 4 次真实失败 → 锁定（抛出 ApiResponseException）
    try {
        $request = Request::create('/api/admin/login', 'POST', ['account' => 'lockoutuser', 'password' => 'wrong']);
        $middleware->handle($request, function () {
            return new JsonResponse(['code' => 0, 'msg' => '密码错误']);
        }, 'admin');
    } catch (ApiResponseException) {
    }
    expect(Cache::store('runtime')->has($key.'_locked'))->toBeTrue()
        ->and((int) RateLimiter::attempts($key))->toBe(0)
        ->and((int) RateLimiter::attempts($lockoutKey))->toBe(0);
});

test('LoginRateLimiter 超过限制后持续被拦截', function () {
    $middleware = new LoginRateLimiter;

    // 先累计 5 次失败
    for ($i = 0; $i < 5; $i++) {
        $request = Request::create('/api/admin/login', 'POST', ['account' => 'blockeduser', 'password' => 'wrong']);
        $middleware->handle($request, function () {
            return new JsonResponse(['code' => 0, 'msg' => '密码错误']);
        }, 'admin');
    }

    // 第 6 次被拦截（即使传入正确密码也不应到达 $next）
    $nextCalled = false;
    try {
        $request = Request::create('/api/admin/login', 'POST', ['account' => 'blockeduser', 'password' => 'correct']);
        $middleware->handle($request, function () use (&$nextCalled) {
            $nextCalled = true;

            return new JsonResponse(['code' => 1]);
        }, 'admin');
    } catch (ApiResponseException) {
        // expected
    }

    expect($nextCalled)->toBeFalse();
});

test('LoginRateLimiter 锁定后即使密码正确也无法登录', function () {
    Cache::store('runtime')->put('admin:lockeduser_locked', true, now()->addHours(24));

    $middleware = new LoginRateLimiter;
    $request = Request::create('/api/admin/login', 'POST', ['account' => 'lockeduser', 'password' => 'correct']);

    $middleware->handle($request, function () {
        return new JsonResponse(['code' => 1, 'data' => ['access_token' => 'xxx']]);
    }, 'admin');
})->throws(ApiResponseException::class);

test('LoginRateLimiter 成功登录清除锁定标记和计数器', function () {
    $middleware = new LoginRateLimiter;
    $key = 'admin:clearuser';
    $lockoutKey = $key.':lockout';

    // 模拟之前有失败记录
    RateLimiter::hit($key, 600);
    RateLimiter::hit($key, 600);
    RateLimiter::hit($lockoutKey, 600);
    RateLimiter::hit($lockoutKey, 600);

    // 成功登录
    $request = Request::create('/api/admin/login', 'POST', ['account' => 'clearuser', 'password' => 'correct']);
    $middleware->handle($request, function () {
        return new JsonResponse(['code' => 1, 'data' => ['access_token' => 'xxx']]);
    }, 'admin');

    expect((int) RateLimiter::attempts($key))->toBe(0)
        ->and((int) RateLimiter::attempts($lockoutKey))->toBe(0)
        ->and(Cache::store('runtime')->has($key.'_locked'))->toBeFalse();
});

// ==========================================
// 配置与隔离
// ==========================================

test('LoginRateLimiter guard 配置覆盖默认值', function () {
    $middleware = new LoginRateLimiter;

    config()->set('auth.login_rate_limiter.default', [
        'max_attempts_per_window' => 5,
        'decay_minutes' => 10,
        'lockout_attempts' => 10,
        'lockout_minutes' => 1440,
        'lockout_counter_decay_minutes' => 1440,
    ]);
    config()->set('auth.login_rate_limiter.guards.admin', [
        'max_attempts_per_window' => 1,
    ]);

    // 第 1 次失败
    $request = Request::create('/api/admin/login', 'POST', ['account' => 'cfguser', 'password' => 'wrong']);
    $middleware->handle($request, function () {
        return new JsonResponse(['code' => 0, 'msg' => '密码错误']);
    }, 'admin');

    // 第 2 次应被限流（因为 admin guard 只允许 1 次）
    $request = Request::create('/api/admin/login', 'POST', ['account' => 'cfguser', 'password' => 'wrong']);
    $middleware->handle($request, function () {
        return new JsonResponse(['code' => 0]);
    }, 'admin');
})->throws(ApiResponseException::class);

test('LoginRateLimiter 自定义锁定阈值跨窗口累积触发锁定', function () {
    $middleware = new LoginRateLimiter;
    $key = 'admin:cfglockuser';

    config()->set('auth.login_rate_limiter.default', [
        'max_attempts_per_window' => 2,
        'decay_minutes' => 10,
        'lockout_attempts' => 3,
        'lockout_minutes' => 60,
        'lockout_counter_decay_minutes' => 60,
    ]);

    // 第一轮：2 次真实失败，触发限流
    for ($i = 0; $i < 2; $i++) {
        $request = Request::create('/api/admin/login', 'POST', ['account' => 'cfglockuser', 'password' => 'wrong']);
        $middleware->handle($request, function () {
            return new JsonResponse(['code' => 0, 'msg' => '密码错误']);
        }, 'admin');
    }

    // 模拟窗口过期
    RateLimiter::clear($key);

    // 第二轮：第 3 次真实失败 → 锁定（抛出 ApiResponseException）
    try {
        $request = Request::create('/api/admin/login', 'POST', ['account' => 'cfglockuser', 'password' => 'wrong']);
        $middleware->handle($request, function () {
            return new JsonResponse(['code' => 0, 'msg' => '密码错误']);
        }, 'admin');
    } catch (ApiResponseException) {
    }

    expect(Cache::store('runtime')->has($key.'_locked'))->toBeTrue();
});

test('LoginRateLimiter 频率限制不影响不同账号', function () {
    $middleware = new LoginRateLimiter;

    // 账号 A 连续失败 5 次
    for ($i = 0; $i < 5; $i++) {
        $request = Request::create('/api/admin/login', 'POST', ['account' => 'userA', 'password' => 'wrong']);
        $middleware->handle($request, function () {
            return new JsonResponse(['code' => 0, 'msg' => '密码错误']);
        }, 'admin');
    }

    // 账号 B 不应受影响
    $request = Request::create('/api/admin/login', 'POST', ['account' => 'userB', 'password' => 'correct']);
    $response = $middleware->handle($request, function () {
        return new JsonResponse(['code' => 1, 'data' => ['access_token' => 'xxx']]);
    }, 'admin');

    expect($response->getData(true)['code'])->toBe(1)
        ->and((int) RateLimiter::attempts('admin:userB'))->toBe(0);
});

test('LoginRateLimiter 账号大小写/空白变体共用同一限流桶（防变体绕过爆破）', function () {
    $middleware = new LoginRateLimiter;

    // 同一账号的大小写 + 前后空白变体：DB 账号匹配为 ci collation（大小写不敏感），本就是同一用户
    // 归一化后 4 个变体应落到同一个 key 'admin:victim@x.com'，而非分散到 4 个桶各计 1 次
    foreach (['victim@x.com', 'Victim@X.com', 'VICTIM@X.COM', '  victim@x.com  '] as $variant) {
        $request = Request::create('/api/admin/login', 'POST', ['account' => $variant, 'password' => 'wrong']);
        $middleware->handle($request, function () {
            return new JsonResponse(['code' => 0, 'msg' => '密码错误']);
        }, 'admin');
    }

    expect((int) RateLimiter::attempts('admin:victim@x.com'))->toBe(4);
});

// ==========================================
// 数据库视为同一账号的写法（全角、软连字符等）
// ==========================================

/**
 * 以 user 守卫对指定账号模拟一次登录失败。
 */
function failUserLogin(LoginRateLimiter $middleware, string $account, string $ip = '127.0.0.1'): void
{
    $request = Request::create('/api/login', 'POST', ['account' => $account, 'password' => 'wrong'], [], [], ['REMOTE_ADDR' => $ip]);
    $middleware->handle($request, fn () => new JsonResponse(['code' => 0, 'msg' => '账号或密码错误']), 'user');
}

test('LoginRateLimiter 数据库判为同一账号的全角写法计入库中账号的限流桶', function () {
    User::factory()->create(['username' => 'Victim']);
    $middleware = new LoginRateLimiter;

    // 每种写法都不超过用户名 20 字节上限，登录接口会照常拿它查库
    $variants = ['ｖictim', 'vｉｃtim', 'VICTIM', 'ｖｉｃｔｉｍ'];
    foreach ($variants as $variant) {
        // 前提：数据库确实把这种写法当成同一账号（CI 的 unicode_520_ci 与 0900_ai_ci 都成立）
        expect(User::where('username', $variant)->exists())->toBeTrue();
        failUserLogin($middleware, $variant);
    }

    expect((int) RateLimiter::attempts('user:victim'))->toBe(count($variants))
        ->and((int) RateLimiter::attempts('user:victim:lockout'))->toBe(count($variants));
});

test('LoginRateLimiter 软连字符写法与数据库判定保持一致', function () {
    User::factory()->create(['username' => 'victim']);
    $middleware = new LoginRateLimiter;
    $variant = "vic\u{00AD}tim";

    failUserLogin($middleware, $variant);

    // 0900_ai_ci 忽略软连字符，能登录同一账号，必须计入同一个桶；其他排序规则下是不同账号，沿用输入值
    if (User::where('username', $variant)->exists()) {
        expect((int) RateLimiter::attempts('user:victim'))->toBe(1);
    } else {
        expect((int) RateLimiter::attempts('user:victim'))->toBe(0)
            ->and((int) RateLimiter::attempts('user:'.$variant))->toBe(1);
    }
});

test('LoginRateLimiter 库中不存在的账号沿用输入值作键', function () {
    User::factory()->create(['username' => 'someone']);
    $middleware = new LoginRateLimiter;

    failUserLogin($middleware, 'Nobody@Example.com');

    expect((int) RateLimiter::attempts('user:nobody@example.com'))->toBe(1);
});

test('LoginRateLimiter 变体写法触发的锁定落在库中账号上，正确写法同样被锁，管理员解锁后恢复', function () {
    config()->set('auth.login_rate_limiter.guards.user', [
        'max_attempts_per_window' => 100,
        'lockout_attempts' => 3,
    ]);
    $user = User::factory()->create([
        'username' => 'Victim',
        'password' => 'correct-password',
        'status' => 1,
    ]);

    // 三种不同写法各输错一次，就达到 3 次锁定阈值
    foreach (['ｖictim', 'vｉctim', 'viｃtim'] as $variant) {
        $this->postJson('/api/login', ['account' => $variant, 'password' => 'wrong-password'])
            ->assertJson(['code' => 0]);
    }

    expect(Cache::store('runtime')->has('user:victim_locked'))->toBeTrue();
    $this->postJson('/api/login', ['account' => 'victim', 'password' => 'correct-password'])
        ->assertJson(['code' => 0, 'msg' => '您的账号已被锁定，请联系管理员或稍后再试']);

    $this->actingAsAdmin()->postJson("/api/admin/user/unlock/$user->id")->assertJson(['code' => 1]);

    $this->withHeaders(['Authorization' => ''])
        ->postJson('/api/login', ['account' => 'victim', 'password' => 'correct-password'])
        ->assertJson(['code' => 1]);
});

// ==========================================
// 同一 IP 的失败总量
// ==========================================

test('LoginRateLimiter 同一 IP 换账号累计失败达到上限后拦截，其他 IP 不受影响', function () {
    config()->set('auth.login_rate_limiter.guards.user', ['ip_max_failures_per_window' => 3]);
    $middleware = new LoginRateLimiter;

    foreach (['spray1', 'spray2', 'spray3'] as $account) {
        failUserLogin($middleware, $account, '10.0.0.1');
    }

    expect(fn () => failUserLogin($middleware, 'spray4', '10.0.0.1'))
        ->toThrow(ApiResponseException::class);

    // 换一个 IP 照常处理
    failUserLogin($middleware, 'spray4', '10.0.0.2');
    expect((int) RateLimiter::attempts('user:spray4'))->toBe(1);
});

test('LoginRateLimiter IP 失败总量不因中途一次登录成功而清零', function () {
    config()->set('auth.login_rate_limiter.guards.user', ['ip_max_failures_per_window' => 3]);
    $middleware = new LoginRateLimiter;

    failUserLogin($middleware, 'spray1', '10.0.0.1');
    failUserLogin($middleware, 'spray2', '10.0.0.1');

    $success = Request::create('/api/login', 'POST', ['account' => 'mine', 'password' => 'ok'], [], [], ['REMOTE_ADDR' => '10.0.0.1']);
    $middleware->handle($success, fn () => new JsonResponse(['code' => 1, 'data' => ['access_token' => 'x']]), 'user');

    failUserLogin($middleware, 'spray3', '10.0.0.1');

    expect(fn () => failUserLogin($middleware, 'spray4', '10.0.0.1'))
        ->toThrow(ApiResponseException::class);
});

test('LoginRateLimiter 默认 IP 失败上限足够宽松，正常输错几次不受影响', function () {
    $middleware = new LoginRateLimiter;

    // 默认 50 次/10 分钟：同一 IP 下几个人各输错几次，不会触发 IP 维度拦截
    foreach (['alice', 'bob', 'carol', 'dave'] as $account) {
        for ($i = 0; $i < 4; $i++) {
            failUserLogin($middleware, $account, '10.0.0.9');
        }
    }

    $ok = Request::create('/api/login', 'POST', ['account' => 'erin', 'password' => 'ok'], [], [], ['REMOTE_ADDR' => '10.0.0.9']);
    $response = $middleware->handle($ok, fn () => new JsonResponse(['code' => 1, 'data' => ['access_token' => 'x']]), 'user');

    expect($response->getData(true)['code'])->toBe(1);
});
