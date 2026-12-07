<?php

namespace App\Http\Controllers\User;

use App\Http\Requests\ApiToken\UpdateRequest as ApiTokenUpdateRequest;
use App\Http\Requests\Callback\StoreRequest as CallbackUpdateRequest;
use App\Http\Requests\DeployToken\UpdateRequest as DeployTokenUpdateRequest;
use App\Http\Requests\Setting\UpdateNotificationPreferenceRequest;
use App\Models\ApiToken;
use App\Models\Callback;
use App\Models\DeployToken;
use App\Models\User;

/**
 * 设置
 */
class SettingController extends BaseController
{
    public function __construct()
    {
        parent::__construct();
    }

    // 获取ApiToken
    public function getApiToken()
    {
        $apiToken = ApiToken::where('user_id', $this->guard->id())->first();
        $this->success($apiToken?->toArray());
    }

    // 更新ApiToken
    public function updateApiToken(ApiTokenUpdateRequest $request)
    {
        $validated = $request->validated();
        $apiToken = ApiToken::where('user_id', $this->guard->id())->first();
        // 如果apiToken不存在，则创建
        if (! $apiToken) {
            if (empty($validated['token'])) {
                $this->error('token 不能为空');
            }
            $validated['user_id'] = $this->guard->id();
            ApiToken::create($validated);
        } else {
            $apiToken->update($validated);
        }
        $this->success();
    }

    // 获取回调设置
    public function getCallback()
    {
        $callback = Callback::where('user_id', $this->guard->id())->first();
        // 如果不存在则返回空
        if (! $callback) {
            $this->success();
        } else {
            $callback->setVisible(['url', 'token', 'status']);
            $this->success($callback->toArray());
        }
    }

    // 更新回调设置
    public function updateCallback(CallbackUpdateRequest $request)
    {
        $validated = $request->validated();
        $callback = Callback::where('user_id', $this->guard->id())->first();
        // 如果不存在则创建
        if (! $callback) {
            $validated['user_id'] = $this->guard->id();
            Callback::create($validated);
        } else {
            $callback->update($validated);
        }
        $this->success();
    }

    // 获取通知设置
    public function getNotificationPreferences(): void
    {
        /** @var User $user */
        $user = $this->guard->user();
        $this->success($user->notification_settings);
    }

    // 更新通知设置
    public function updateNotificationPreferences(UpdateNotificationPreferenceRequest $request): void
    {
        /** @var User $user */
        $user = $this->guard->user();
        $user->notification_settings = $request->validated();
        $user->save();

        $this->success($user->notification_settings);
    }

    // 获取 Deploy Token
    public function getDeployToken(): void
    {
        $deployToken = DeployToken::where('user_id', $this->guard->id())->first();
        $this->success($deployToken?->toArray());
    }

    // 更新 Deploy Token
    public function updateDeployToken(DeployTokenUpdateRequest $request): void
    {
        $validated = $request->validated();
        $deployToken = DeployToken::where('user_id', $this->guard->id())->first();

        // 如果不存在则创建
        if (! $deployToken) {
            if (empty($validated['token'])) {
                $this->error('token 不能为空');
            }
            $validated['user_id'] = $this->guard->id();
            DeployToken::create($validated);
        } else {
            $deployToken->update($validated);
        }

        $this->success();
    }

    // 删除 Deploy Token
    public function deleteDeployToken(): void
    {
        // 只删启用中的：被管理员禁用的令牌若能删除，会员再新建一个（默认启用）就绕过了禁用
        DeployToken::where('user_id', $this->guard->id())->where('status', 1)->delete();

        if (DeployToken::where('user_id', $this->guard->id())->exists()) {
            $this->error('部署令牌已被管理员禁用，不能删除');
        }

        $this->success();
    }

    // 获取自动续签设置
    public function getAutoPreferences(): void
    {
        /** @var User $user */
        $user = $this->guard->user();
        $this->success($user->auto_settings);
    }

    // 更新自动续签设置
    public function updateAutoPreferences(): void
    {
        /** @var User $user */
        $user = $this->guard->user();

        $validated = request()->validate([
            'auto_renew' => 'boolean',
            'auto_reissue' => 'boolean',
        ]);

        $user->auto_settings = array_merge($user->auto_settings, $validated);
        $user->save();

        $this->success($user->auto_settings);
    }
}
