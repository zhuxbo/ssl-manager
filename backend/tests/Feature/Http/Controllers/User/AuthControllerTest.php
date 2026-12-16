<?php

use App\Models\User;
use App\Models\UserRefreshToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Tests\Traits\ActsAsAdmin;
use Tests\Traits\ActsAsUser;
use Tymon\JWTAuth\JWT;

uses(ActsAsUser::class, ActsAsAdmin::class);

test('用户登录成功', function () {
    $user = User::factory()->create([
        'password' => 'password123',
        'status' => 1,
    ]);

    $response = $this->postJson('/api/login', [
        'account' => $user->email,
        'password' => 'password123',
    ]);

    $response
        ->assertOk()
        ->assertJson(['code' => 1])
        ->assertJsonStructure(['data' => ['access_token', 'refresh_token', 'username', 'balance']]);

    $plainRefreshToken = $response->json('data.refresh_token');
    $storedRefreshToken = UserRefreshToken::where('user_id', $user->id)->first();

    expect($storedRefreshToken)->not->toBeNull();
    expect($storedRefreshToken?->refresh_token)->toBe(hash('sha256', $plainRefreshToken));
    expect($user->fresh()->last_login_at)->not->toBeNull();
    expect($user->fresh()->last_login_ip)->not->toBeNull();
});

test('登录-显式 null 账号或密码不再 500（input 默认值对显式 null 不生效）', function () {
    $this->postJson('/api/login', [
        'account' => null,
        'password' => null,
    ])
        ->assertOk()
        ->assertJson(['code' => 0, 'msg' => '账号或密码不能为空']);
});

test('用户登录失败-密码错误', function () {
    $user = User::factory()->create([
        'password' => 'password123',
    ]);

    $this->postJson('/api/login', [
        'account' => $user->email,
        'password' => 'wrong_password',
    ])
        ->assertOk()
        ->assertJson(['code' => 0]);

    expect(UserRefreshToken::count())->toBe(0);
});

test('用户注册成功', function () {
    Cache::store('runtime')->put('verify_code_register_newuser@example.com', '123456', 600);

    $response = $this->postJson('/api/register', [
        'username' => 'newuser123',
        'email' => 'newuser@example.com',
        'password' => 'password123',
        'code' => '123456',
    ]);

    $response
        ->assertOk()
        ->assertJson(['code' => 1])
        ->assertJsonStructure(['data' => ['access_token', 'refresh_token', 'username']]);

    $user = User::where('email', 'newuser@example.com')->first();
    expect($user)->not->toBeNull();
    expect($user?->email_verified_at)->not->toBeNull();
    expect(UserRefreshToken::where('user_id', $user?->id)->count())->toBe(1);
});

test('用户注册失败-用户名已存在', function () {
    $user = User::factory()->create();

    $this->postJson('/api/register', [
        'username' => $user->username,
        'email' => 'another@example.com',
        'password' => 'password123',
        'code' => '123456',
    ])
        ->assertOk()
        ->assertJson(['code' => 0]);
});

test('用户注册失败-验证码为空', function () {
    $this->postJson('/api/register', [
        'username' => 'newuser456',
        'email' => 'newuser456@example.com',
        'password' => 'password123',
        'code' => '',
    ])
        ->assertOk()
        ->assertJson(['code' => 0]);
});

test('重置密码成功', function () {
    $user = User::factory()->create([
        'email' => 'reset@example.com',
        'token_version' => 0,
    ]);
    // 忘记密码意味着账号可能已失陷：重置前的会话 refresh token 必须被全部吊销
    UserRefreshToken::createToken($user->id);
    UserRefreshToken::createToken($user->id);
    expect(UserRefreshToken::where('user_id', $user->id)->count())->toBe(2);

    Cache::store('runtime')->put('verify_code_reset_reset@example.com', '123456', 600);

    $this->postJson('/api/reset-password', [
        'email' => 'reset@example.com',
        'password' => 'newpassword123',
        'code' => '123456',
    ])
        ->assertOk()
        ->assertJson(['code' => 1]);

    $user->refresh();
    expect(Hash::check('newpassword123', $user->password))->toBeTrue();
    // 重置后吊销所有旧会话：refresh token 清空 + token_version bump + logout_at 落地
    expect(UserRefreshToken::where('user_id', $user->id)->count())->toBe(0);
    expect($user->token_version)->toBe(1);
    expect($user->logout_at)->not->toBeNull();
});

test('重置密码-数据库判为相同的同形邮箱不会改掉他人密码', function (string $lookalike) {
    $user = User::factory()->create([
        'email' => 'victim@example.com',
        'password' => 'original-password',
        'token_version' => 0,
    ]);
    // 前提：数据库排序规则确实把同形邮箱当成同一个（CI 的 unicode_520_ci 与 0900_ai_ci 都成立）
    expect(User::where('email', $lookalike)->exists())->toBeTrue();

    // 验证码发到同形邮箱，攻击者能收到
    Cache::store('runtime')->put('verify_code_reset_'.$lookalike, '654321', 600);

    // 对外仍是统一的成功式响应，不暴露邮箱是否注册
    $this->postJson('/api/reset-password', [
        'email' => $lookalike,
        'password' => 'attacker-password',
        'code' => '654321',
    ])
        ->assertOk()
        ->assertJson(['code' => 1]);

    $user->refresh();
    expect(Hash::check('original-password', $user->password))->toBeTrue()
        ->and(Hash::check('attacker-password', $user->password))->toBeFalse()
        ->and($user->token_version)->toBe(0);
})->with([
    '域名带重音' => ['victim@exämple.com'],
    '用户名带重音' => ['víctim@example.com'],
]);

test('重置密码-大小写不同的同一邮箱仍可正常重置', function () {
    $user = User::factory()->create(['email' => 'reset@example.com']);
    Cache::store('runtime')->put('verify_code_reset_Reset@Example.COM', '123456', 600);

    $this->postJson('/api/reset-password', [
        'email' => 'Reset@Example.COM',
        'password' => 'newpassword123',
        'code' => '123456',
    ])
        ->assertOk()
        ->assertJson(['code' => 1]);

    expect(Hash::check('newpassword123', $user->fresh()->password))->toBeTrue();
});

test('重置密码-验证码无效返回错误', function () {
    // 安全修复：去掉 exists:users,email 校验（不再通过 errors.email 暴露邮箱是否注册）
    expectsBreakingChange('audit-2026-06: reset-password 移除 exists:users,email 枚举校验，未注册邮箱不再返回 errors.email');

    $this->postJson('/api/reset-password', [
        'email' => 'nonexistent@example.com',
        'password' => 'newpassword123',
        'code' => '123456',
    ])
        ->assertOk()
        ->assertJson(['code' => 0]);
});

test('重置密码-不暴露邮箱是否注册（账号枚举消歧）', function () {
    expectsBreakingChange('audit-2026-06: reset-password 对存在/不存在邮箱统一返回成功式响应');
    // 已注册邮箱：缓存有效验证码 → 成功
    $user = User::factory()->create(['email' => 'exists@example.com']);
    Cache::store('runtime')->put('verify_code_reset_exists@example.com', '111111', 600);

    $existsResponse = $this->postJson('/api/reset-password', [
        'email' => 'exists@example.com',
        'password' => 'newpassword123',
        'code' => '111111',
    ])->assertOk();

    // 未注册邮箱：同样存在一个有效验证码（攻击者对任意邮箱触发过 send-code）
    Cache::store('runtime')->put('verify_code_reset_ghost@example.com', '222222', 600);

    $ghostResponse = $this->postJson('/api/reset-password', [
        'email' => 'ghost@example.com',
        'password' => 'newpassword123',
        'code' => '222222',
    ])->assertOk();

    // 两者对外响应不可区分（均 code=1），不泄露邮箱注册状态
    expect($existsResponse->json('code'))->toBe(1);
    expect($ghostResponse->json('code'))->toBe(1);

    // 内部仅对已注册邮箱真正改密；幽灵邮箱不会创建用户
    expect(Hash::check('newpassword123', $user->fresh()->password))->toBeTrue();
    expect(User::where('email', 'ghost@example.com')->exists())->toBeFalse();
});

test('获取当前用户信息', function () {
    $user = User::factory()->create();

    $this->actingAsUser($user)
        ->getJson('/api/me')
        ->assertOk()
        ->assertJson(['code' => 1])
        ->assertJsonStructure(['data' => ['username', 'email', 'balance']]);
});

test('获取用户信息-未认证返回错误', function () {
    $this->getJson('/api/me')
        ->assertUnauthorized();
});

test('用户不能修改用户名', function () {
    $user = User::factory()->create();

    $this->actingAsUser($user)
        ->patchJson('/api/update-username', [
            'username' => 'updated_username',
        ])
        ->assertOk()
        ->assertJson(['code' => 0, 'msg' => '用户名不允许修改']);

    expect($user->fresh()->username)->toBe($user->username);
});

test('修改密码成功', function () {
    $user = User::factory()->create([
        'password' => 'oldpassword',
    ]);

    $this->actingAsUser($user)
        ->patchJson('/api/update-password', [
            'oldPassword' => 'oldpassword',
            'newPassword' => 'newpassword123',
        ])
        ->assertOk()
        ->assertJson(['code' => 1]);

    expect(Hash::check('newpassword123', $user->fresh()->password))->toBeTrue();
});

test('修改密码后吊销所有旧 refresh token 并 bump token_version', function () {
    $user = User::factory()->create([
        'password' => 'oldpassword',
        'token_version' => 0,
    ]);
    // 模拟改密前已有的多个会话 refresh token
    UserRefreshToken::createToken($user->id);
    UserRefreshToken::createToken($user->id);
    expect(UserRefreshToken::where('user_id', $user->id)->count())->toBe(2);

    $this->actingAsUser($user)
        ->patchJson('/api/update-password', [
            'oldPassword' => 'oldpassword',
            'newPassword' => 'newpassword123',
        ])
        ->assertOk()
        ->assertJson(['code' => 1]);

    $user->refresh();
    // 旧 refresh token 全部失效（旧会话无法再续期）
    expect(UserRefreshToken::where('user_id', $user->id)->count())->toBe(0);
    // token_version bump，旧 access token 进入黑名单（与 logout 一致）
    expect($user->token_version)->toBe(1);
    expect($user->logout_at)->not->toBeNull();
});

test('修改密码失败-旧密码错误', function () {
    $user = User::factory()->create([
        'password' => 'oldpassword',
        'token_version' => 0,
    ]);
    UserRefreshToken::createToken($user->id);

    $this->actingAsUser($user)
        ->patchJson('/api/update-password', [
            'oldPassword' => 'wrongpassword',
            'newPassword' => 'newpassword123',
        ])
        ->assertOk()
        ->assertJson(['code' => 0]);

    // 改密失败不得吊销现有会话
    $user->refresh();
    expect($user->token_version)->toBe(0);
    expect(UserRefreshToken::where('user_id', $user->id)->count())->toBe(1);
});

test('修改密码失败-新旧密码相同', function () {
    $user = User::factory()->create([
        'password' => 'samepassword',
    ]);

    $this->actingAsUser($user)
        ->patchJson('/api/update-password', [
            'oldPassword' => 'samepassword',
            'newPassword' => 'samepassword',
        ])
        ->assertOk()
        ->assertJson(['code' => 0]);
});

test('绑定邮箱成功', function () {
    $user = User::factory()->create();

    Cache::store('runtime')->put('verify_code_bind_newemail@example.com', '123456', 600);

    $this->actingAsUser($user)
        ->patchJson('/api/bind-email', [
            'email' => 'newemail@example.com',
            'code' => '123456',
        ])
        ->assertOk()
        ->assertJson(['code' => 1]);

    expect($user->fresh()->email)->toBe('newemail@example.com');
});

test('退出登录成功', function () {
    $user = User::factory()->create();
    UserRefreshToken::createToken($user->id);
    UserRefreshToken::createToken($user->id);
    expect(UserRefreshToken::where('user_id', $user->id)->count())->toBe(2);

    $this->actingAsUser($user)
        ->deleteJson('/api/logout')
        ->assertOk()
        ->assertJson(['code' => 1]);

    $user->refresh();
    expect($user->token_version)->toBe(1);
    expect($user->logout_at)->not->toBeNull();
    expect(UserRefreshToken::where('user_id', $user->id)->count())->toBe(0);
});

test('绑定手机号后保存验证时间且管理员详情返回已验证状态', function (?string $originalMobile) {
    $user = User::factory()->create(['mobile' => $originalMobile]);
    $mobile = '13800138000';
    Cache::store('runtime')->put('verify_code_bind_'.$mobile, '123456', 600);

    $this->actingAsUser($user)->patchJson('/api/bind-mobile', [
        'mobile' => $mobile,
        'code' => '123456',
    ])->assertOk()->assertJson(['code' => 1]);

    $user->refresh();
    expect($user->mobile)->toBe($mobile);
    expect($user->mobile_verified_at)->not->toBeNull();

    // 模拟独立的管理员请求，清除测试进程复用的用户认证状态。
    app('auth')->forgetGuards();
    app(JWT::class)->unsetToken();

    $this->actingAsAdmin()->getJson("/api/admin/user/$user->id")
        ->assertOk()
        ->assertJson(['code' => 1])
        ->assertJsonPath('data.mobile', $mobile)
        ->assertJsonPath('data.mobile_verified_at', $user->mobile_verified_at);
})->with([null, '13800138000', '13800138001']);

test('绑定手机号验证码错误不改变号码及验证状态', function () {
    $user = User::factory()->create(['mobile' => '13800138001']);
    Cache::store('runtime')->put('verify_code_bind_13800138000', '123456', 600);

    $this->actingAsUser($user)->patchJson('/api/bind-mobile', [
        'mobile' => '13800138000',
        'code' => '654321',
    ])->assertOk()->assertJson(['code' => 0]);

    expect($user->fresh()->mobile)->toBe('13800138001');
    expect($user->fresh()->mobile_verified_at)->toBeNull();
});
