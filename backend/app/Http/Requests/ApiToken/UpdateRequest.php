<?php

namespace App\Http\Requests\ApiToken;

use App\Http\Requests\BaseRequest;

class UpdateRequest extends BaseRequest
{
    public function rules(): array
    {
        $apiTokenId = $this->route('id', 0);

        $rules = [
            'user_id' => 'required|integer|exists:users,id|unique:api_tokens,user_id,'.$apiTokenId,
            // 新设令牌至少 32 位（前端“生成”按钮产出 64 位）；留空表示不修改，已有令牌不受影响
            'token' => 'nullable|string|min:32|max:128',
            'allowed_ips' => 'nullable|array',
            'allowed_ips.*' => 'ip',
            // 会员端自设的限流值设上限；管理端可按客户需要设置更高值
            'rate_limit' => $this->isUserRoute() ? 'nullable|integer|min:0|max:1000' : 'nullable|integer',
            'status' => 'nullable|integer',
        ];

        // 启用/禁用由管理员决定：会员端不接收 status，否则会员能把被禁用的令牌自己打开
        if ($this->isUserRoute()) {
            unset($rules['status']);
        }

        return $rules;
    }

    /**
     * 处理请求参数，过滤allowed_ips中的空值
     */
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        if (isset($this->allowed_ips) && is_array($this->allowed_ips)) {
            $this->merge([
                'allowed_ips' => array_values(array_filter($this->allowed_ips, function ($ip) {
                    return ! empty(trim($ip));
                })),
            ]);
        }
    }

    /**
     * 获取验证后的数据，并移除空的 token 字段
     */
    public function validated($key = null, $default = null)
    {
        $validated = parent::validated($key, $default);

        // 如果是获取所有验证数据（$key 为 null），且 token 为空，则移除 token 字段
        if ($key === null && is_array($validated) && array_key_exists('token', $validated) && empty($validated['token'])) {
            unset($validated['token']);
        }

        return $validated;
    }
}
