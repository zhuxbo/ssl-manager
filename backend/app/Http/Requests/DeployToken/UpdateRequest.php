<?php

namespace App\Http\Requests\DeployToken;

use App\Http\Requests\BaseRequest;

class UpdateRequest extends BaseRequest
{
    public function rules(): array
    {
        $rules = [
            'token' => 'nullable|string|size:32',
            'allowed_ips' => 'nullable|array',
            'allowed_ips.*' => 'ip',
            'rate_limit' => 'nullable|integer|min:1|max:1000',
            'status' => 'nullable|integer|in:0,1',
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
}
