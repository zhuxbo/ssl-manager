<?php

namespace App\Http\Middleware;

use App\Traits\ApiResponse;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

class LoginRateLimiter
{
    use ApiResponse;

    /**
     * 处理传入的请求
     *
     * @param  string  $guard  认证守卫名称 (admin|user)
     */
    public function handle(Request $request, Closure $next, string $guard): mixed
    {
        $ip = $this->getRequestIpAddress($request);
        $key = $guard.':'.$ip;
        // 归一化 account（小写 + 去空白）再拼 key：DB 账号匹配（username/email/mobile）在 ci collation 下大小写不敏感，
        // 同一账号的大小写/空白变体本就是同一用户，归一化后共用同一限流桶，防变体分散绕过爆破限制（不会误并不同用户）
        $account = mb_strtolower(trim($request->input('account') ?? ''));
        if ($account !== '') {
            $key = $guard.':'.$this->canonicalAccount($guard, $account);
        }
        // 独立累计失败计数，用于账号锁定，不受短期限流窗口影响
        $lockoutCounterKey = $key.':lockout';
        // 来源 IP 的失败总量：同一 IP 换着账号名各试几次时，账号维度的计数拦不住
        $ipFailureKey = $guard.':ip-failures:'.$ip;

        $limiterConfig = $this->getLimiterConfig($guard);

        // 检查该账号是否被锁定
        if (Cache::store('runtime')->has($key.'_locked')) {
            $this->error('您的账号已被锁定，请联系管理员或稍后再试');
        }

        // 限流窗口配置
        $maxAttemptsPerWindow = $limiterConfig['max_attempts_per_window'];
        $decayMinutes = $limiterConfig['decay_minutes'];
        $lockoutAttempts = $limiterConfig['lockout_attempts'];
        $lockoutMinutes = $limiterConfig['lockout_minutes'];
        $lockoutCounterDecayMinutes = $limiterConfig['lockout_counter_decay_minutes'];

        // 检查是否超过限制 (在执行实际登录前)
        // 注意：tooManyAttempts 与 hit 之间存在轻微 TOCTOU 竞态，高并发下可能被多绕过 1-2 次请求，
        // 对登录场景影响可忽略，如需严格原子性可改用 Redis Lua 脚本。
        if (RateLimiter::tooManyAttempts($key, $maxAttemptsPerWindow)) {
            $seconds = RateLimiter::availableIn($key);
            $this->error('尝试次数过多，请'.$seconds.'秒后再试');
        }

        if (RateLimiter::tooManyAttempts($ipFailureKey, $limiterConfig['ip_max_failures_per_window'])) {
            $seconds = RateLimiter::availableIn($ipFailureKey);
            $this->error('尝试次数过多，请'.$seconds.'秒后再试');
        }

        $response = $next($request);

        // $response 是 Illuminate\\Http\\JsonResponse (因为控制器抛出 ApiResponseException)
        $responseData = $response->getData(true);

        $code = isset($responseData['code']) ? (int) $responseData['code'] : null;

        if ($code === 1) {
            // 登录成功，重置 RateLimiter 计数器 和 Cache 锁定标记 (如果存在)
            RateLimiter::clear($key);
            RateLimiter::clear($lockoutCounterKey);
            Cache::store('runtime')->forget($key.'_locked');
        } elseif ($code === 0) {
            // 登录失败，增加计数器（仅业务逻辑错误，验证错误等不计入）
            RateLimiter::hit($key, $decayMinutes * 60);
            RateLimiter::hit($lockoutCounterKey, $lockoutCounterDecayMinutes * 60);
            // IP 失败总量只累加不随登录成功清零，避免穿插一次成功登录就重置
            RateLimiter::hit($ipFailureKey, $limiterConfig['ip_decay_minutes'] * 60);

            $attempts = (int) RateLimiter::attempts($lockoutCounterKey);
            // 如果失败次数累计达到锁定阈值，锁定账号
            if ($attempts >= $lockoutAttempts) {
                Cache::store('runtime')->put($key.'_locked', true, now()->addMinutes($lockoutMinutes));
                // 锁定后清理计数器，避免解锁后继承旧失败次数
                RateLimiter::clear($key);
                RateLimiter::clear($lockoutCounterKey);
                $this->error('您的账号已被锁定，请联系管理员或稍后再试');
            }
        }
        // 对于其他类型的失败 (例如验证错误，通常有不同的HTTP状态码或没有 'code' 字段)，
        // 不计入登录失败尝试。

        return $response;
    }

    /**
     * 获取请求IP地址
     */
    protected function getRequestIpAddress(Request $request): string
    {
        return $request->ip() ?? '127.0.0.1';
    }

    /**
     * 把输入的账号换成数据库里实际存的那个登录标识，再拼限流键。
     *
     * MySQL 默认排序规则会把全角字母、软连字符等变体当成同一账号（ａｄｍｉｎ、ad­min 都能登录 admin），
     * 只做小写化时每种写法各得一个新桶，可无限换写法绕过爆破限制。这里按登录时相同的字段规则查一次库：
     * 命中就用库里的原值（同样小写化），所以键的格式和管理员解锁时清理的键保持一致；没命中或查询失败
     * 沿用输入值，行为与原来相同。
     */
    protected function canonicalAccount(string $guard, string $account): string
    {
        $provider = config("auth.guards.$guard.provider");
        $model = is_string($provider) ? config("auth.providers.$provider.model") : null;
        if (! is_string($model) || ! is_a($model, Model::class, true)) {
            return $account;
        }

        // 字段判定与 App\Http\Traits\AuthController::getCredentials 一致
        $column = match (true) {
            filter_var($account, FILTER_VALIDATE_EMAIL) !== false => 'email',
            preg_match('/^1[3-9]\d{9}$/', $account) === 1 => 'mobile',
            default => 'username',
        };

        try {
            $stored = $model::query()->where($column, $account)->value($column);
        } catch (Throwable) {
            return $account;
        }

        return is_string($stored) && trim($stored) !== '' ? mb_strtolower(trim($stored)) : $account;
    }

    /**
     * 获取限流配置（支持默认配置 + guard 覆盖）
     */
    protected function getLimiterConfig(string $guard): array
    {
        $defaultConfig = config('auth.login_rate_limiter.default', []);
        $guardConfig = config("auth.login_rate_limiter.guards.$guard", []);
        $config = array_merge($defaultConfig, is_array($guardConfig) ? $guardConfig : []);

        return [
            'max_attempts_per_window' => max(1, (int) ($config['max_attempts_per_window'] ?? 5)),
            'decay_minutes' => max(1, (int) ($config['decay_minutes'] ?? 10)),
            'lockout_attempts' => max(1, (int) ($config['lockout_attempts'] ?? 10)),
            'lockout_minutes' => max(1, (int) ($config['lockout_minutes'] ?? 24 * 60)),
            'lockout_counter_decay_minutes' => max(1, (int) ($config['lockout_counter_decay_minutes'] ?? 24 * 60)),
            'ip_max_failures_per_window' => max(1, (int) ($config['ip_max_failures_per_window'] ?? 50)),
            'ip_decay_minutes' => max(1, (int) ($config['ip_decay_minutes'] ?? 10)),
        ];
    }
}
