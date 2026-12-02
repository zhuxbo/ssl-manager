<?php

use App\Models\ApiToken;
use App\Models\DeployToken;
use App\Models\User;
use Tests\Traits\ActsAsUser;

uses(ActsAsUser::class);

test('获取 API Token-无记录返回空', function () {
    $user = User::factory()->create();

    $this->actingAsUser($user)
        ->getJson('/api/setting/api-token')
        ->assertOk()
        ->assertJson(['code' => 1]);
});

test('获取 API Token-已有记录', function () {
    $user = User::factory()->create();
    ApiToken::factory()->create(['user_id' => $user->id]);

    $this->actingAsUser($user)
        ->getJson('/api/setting/api-token')
        ->assertOk()
        ->assertJson(['code' => 1]);
});

test('更新 API Token-创建新记录', function () {
    $user = User::factory()->create();

    $this->actingAsUser($user)
        ->putJson('/api/setting/api-token', [
            'token' => 'new_token_string_1234567890abcdefgh',
        ])
        ->assertOk()
        ->assertJson(['code' => 1]);

    expect(ApiToken::where('user_id', $user->id)->exists())->toBeTrue();
});

test('更新 API Token-更新已有记录', function () {
    $user = User::factory()->create();
    ApiToken::factory()->create(['user_id' => $user->id]);

    $this->actingAsUser($user)
        ->putJson('/api/setting/api-token', [
            'token' => 'updated_token_string_1234567890abcd',
        ])
        ->assertOk()
        ->assertJson(['code' => 1]);
});

test('更新 API Token-拒绝少于 32 位的令牌', function () {
    $user = User::factory()->create();

    $response = $this->actingAsUser($user)
        ->putJson('/api/setting/api-token', ['token' => 'short123']);

    $response->assertOk()->assertJson(['code' => 0]);
    expect($response->json('errors.token'))->not->toBeEmpty()
        ->and(ApiToken::where('user_id', $user->id)->exists())->toBeFalse();
});

test('更新 API Token-会员自设的限流值不超过 1000', function () {
    $user = User::factory()->create();
    ApiToken::factory()->create(['user_id' => $user->id, 'rate_limit' => 60]);

    $this->actingAsUser($user)
        ->putJson('/api/setting/api-token', ['rate_limit' => 5000])
        ->assertOk()
        ->assertJson(['code' => 0]);
    expect(ApiToken::where('user_id', $user->id)->value('rate_limit'))->toBe(60);

    $this->actingAsUser($user)
        ->putJson('/api/setting/api-token', ['rate_limit' => 500])
        ->assertOk()
        ->assertJson(['code' => 1]);
    expect(ApiToken::where('user_id', $user->id)->value('rate_limit'))->toBe(500);
});

test('更新 API Token-按页面提交方式只改 IP 白名单时保留原令牌', function () {
    $user = User::factory()->create();
    $token = ApiToken::factory()->create(['user_id' => $user->id]);
    $original = $token->token;

    // 与会员端页面提交的字段一致：令牌留空表示不修改
    $this->actingAsUser($user)
        ->putJson('/api/setting/api-token', [
            'api_url' => 'https://example.com/api/v2',
            'token' => '',
            'allowed_ips' => ['203.0.113.7'],
        ])
        ->assertOk()
        ->assertJson(['code' => 1]);

    $fresh = $token->fresh();
    expect($fresh->token)->toBe($original)
        ->and($fresh->allowed_ips)->toBe(['203.0.113.7']);
});

test('获取回调设置-无记录', function () {
    $user = User::factory()->create();

    $this->actingAsUser($user)
        ->getJson('/api/setting/callback')
        ->assertOk()
        ->assertJson(['code' => 1]);
});

test('更新回调设置', function () {
    $user = User::factory()->create();

    $this->actingAsUser($user)
        ->putJson('/api/setting/callback', [
            'url' => 'https://example.com/callback',
            'token' => 'callback_token',
            'status' => 1,
        ])
        ->assertOk()
        ->assertJson(['code' => 1]);
});

test('获取通知设置', function () {
    $user = User::factory()->create();

    $this->actingAsUser($user)
        ->getJson('/api/setting/notification-preferences')
        ->assertOk()
        ->assertJson(['code' => 1]);
});

test('更新通知设置', function () {
    $user = User::factory()->create();

    $this->actingAsUser($user)
        ->putJson('/api/setting/notification-preferences', [
            'cert_issued' => false,
            'cert_expire' => true,
        ])
        ->assertOk()
        ->assertJson(['code' => 1]);
});

test('获取 Deploy Token-无记录', function () {
    $user = User::factory()->create();

    $this->actingAsUser($user)
        ->getJson('/api/setting/deploy-token')
        ->assertOk()
        ->assertJson(['code' => 1]);
});

test('获取 Deploy Token-已有记录', function () {
    $user = User::factory()->create();
    DeployToken::factory()->create(['user_id' => $user->id]);

    $this->actingAsUser($user)
        ->getJson('/api/setting/deploy-token')
        ->assertOk()
        ->assertJson(['code' => 1]);
});

test('更新 Deploy Token-创建新记录', function () {
    $user = User::factory()->create();

    $this->actingAsUser($user)
        ->putJson('/api/setting/deploy-token', [
            'token' => 'abcdefghijklmnopqrstuvwxyz012345',
        ])
        ->assertOk()
        ->assertJson(['code' => 1]);

    expect(DeployToken::where('user_id', $user->id)->exists())->toBeTrue();
});

test('会员不能启用被管理员禁用的 API 令牌，其余设置照常保存', function () {
    $user = User::factory()->create();
    $token = ApiToken::factory()->create(['user_id' => $user->id, 'status' => 0]);

    $this->actingAsUser($user)
        ->putJson('/api/setting/api-token', [
            'status' => 1,
            'allowed_ips' => ['203.0.113.7'],
        ])
        ->assertOk()
        ->assertJson(['code' => 1]);

    $fresh = $token->fresh();
    expect($fresh->status)->toBe(0)
        ->and($fresh->allowed_ips)->toBe(['203.0.113.7']);
});

test('会员不能启用被管理员禁用的部署令牌，换新令牌后仍是禁用', function () {
    $user = User::factory()->create();
    $token = DeployToken::factory()->create(['user_id' => $user->id, 'status' => 0]);

    $this->actingAsUser($user)
        ->putJson('/api/setting/deploy-token', [
            'token' => 'abcdefghijklmnopqrstuvwxyz012345',
            'status' => 1,
        ])
        ->assertOk()
        ->assertJson(['code' => 1]);

    expect((int) $token->fresh()->status)->toBe(0);
});

test('会员不能删除被禁用的部署令牌再新建一个', function () {
    $user = User::factory()->create();
    $token = DeployToken::factory()->create(['user_id' => $user->id, 'status' => 0]);

    $this->actingAsUser($user)
        ->deleteJson('/api/setting/deploy-token')
        ->assertOk()
        ->assertJson(['code' => 0]);

    expect(DeployToken::where('user_id', $user->id)->pluck('id')->all())->toBe([$token->id])
        ->and((int) $token->fresh()->status)->toBe(0);
});

test('没有部署令牌时删除仍返回成功', function () {
    $this->actingAsUser(User::factory()->create())
        ->deleteJson('/api/setting/deploy-token')
        ->assertOk()
        ->assertJson(['code' => 1]);
});

test('删除 Deploy Token', function () {
    $user = User::factory()->create();
    DeployToken::factory()->create(['user_id' => $user->id]);

    $this->actingAsUser($user)
        ->deleteJson('/api/setting/deploy-token')
        ->assertOk()
        ->assertJson(['code' => 1]);

    expect(DeployToken::where('user_id', $user->id)->exists())->toBeFalse();
});

test('获取自动续签设置', function () {
    $user = User::factory()->create();

    $this->actingAsUser($user)
        ->getJson('/api/setting/auto-preferences')
        ->assertOk()
        ->assertJson(['code' => 1]);
});

test('更新自动续签设置', function () {
    $user = User::factory()->create();

    $this->actingAsUser($user)
        ->putJson('/api/setting/auto-preferences', [
            'auto_renew' => true,
            'auto_reissue' => false,
        ])
        ->assertOk()
        ->assertJson(['code' => 1]);

    $autoSettings = $user->fresh()->auto_settings;
    expect($autoSettings['auto_renew'])->toBeTrue();
    expect($autoSettings['auto_reissue'])->toBeFalse();
});

test('设置-未认证', function () {
    $this->getJson('/api/setting/api-token')
        ->assertUnauthorized();
});
