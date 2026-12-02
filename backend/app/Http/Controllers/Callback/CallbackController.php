<?php

declare(strict_types=1);

namespace App\Http\Controllers\Callback;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\Order\Action;
use App\Services\Order\Document\ReviewHints;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use PDOException;
use Throwable;

class CallbackController extends Controller
{
    /** @var array<int, int> */
    private const TASK_DEADLOCK_RETRY_DELAYS_MS = [25, 75];

    public function index(Request $request, string $endpoint = 'default'): JsonResponse
    {
        $review = ($request->isMethod('GET') ? $request->query('kind') : $request->post('kind')) === 'certum_review_v1';
        if ($request->isMethod('GET') && ! $review) {
            abort(404);
        }

        $config = get_system_setting('callback', $endpoint);

        if (! $config && $endpoint !== 'default') {
            $config = get_system_setting('callback', 'default');
        }

        if ($review && (! $config || (empty($config['token']) && empty($config['allowed_ips'])))) {
            abort(404);
        }

        if (! $config) {
            $this->error('Endpoint not configured');
        }

        // token 与 allowed_ips 均未配置则拒绝回调：防出厂默认双空（SettingSeeder 出厂 token=''/allowed_ips=''）
        // 裸奔被刷 sync / 探测 api_id 存在性。配置任一即按下方规则校验（允许「仅 IP 白名单」或「仅 token」）
        if (empty($config['token']) && empty($config['allowed_ips'])) {
            $this->error('回调未配置鉴权');
        }

        // IP 白名单校验
        if (! empty($config['allowed_ips'])) {
            $allowedIps = array_map('trim', explode(',', $config['allowed_ips']));
            if (! in_array($request->ip(), $allowedIps)) {
                $review && abort(403);
                $this->error('IP not allowed');
            }
        }

        // Token 校验
        if (! empty($config['token'])) {
            $token = $review
                ? ($request->isMethod('GET') ? $request->header('TOKEN', '') : $request->post('token', ''))
                : ($request->input('token') ?? $request->input('password') ?? $request->server('TOKEN') ?? '');

            if ($review && (! is_string($token) || ! hash_equals($config['token'], $token))) {
                abort(403);
            }
            if (! hash_equals($config['token'], $token)) {
                $this->error('Invalid token');
            }
        }

        if ($review) {
            return app(ReviewHints::class)->handle($request, $endpoint, $config);
        }

        // 获取订单 API ID
        $idField = $config['id_field'] ?: 'id';
        $apiId = $request->input($idField);
        // 上游单号只按字符串匹配：整数会触发 MySQL 文本转数字比较，命中不相关的订单
        $apiId = is_scalar($apiId) ? (string) $apiId : '';

        if ($apiId === '') {
            $this->error('Missing ID');
        }

        // 查询订单
        $query = Order::with('latestCert')
            ->whereHas('latestCert', fn ($q) => $q->where('api_id', $apiId));

        if (! empty($config['sources'])) {
            $sources = array_map('trim', explode(',', $config['sources']));
            $query->whereHas('product', fn ($q) => $q->whereIn('source', $sources));
        }

        $order = $query->first();

        if (! $order) {
            $this->error('Order not found');
        }

        if (in_array($order->latestCert->status, ['processing', 'active', 'approving'])) {
            // 上游回调通常有较短请求超时；仅对会立即回滚的 MySQL 1213 做毫秒级局部重试。
            // 1205 锁等待可能已耗时接近 innodb_lock_wait_timeout，不在这里继续放大等待。
            retry(
                self::TASK_DEADLOCK_RETRY_DELAYS_MS,
                fn () => app(Action::class)->createTask($order->id, 'sync'),
                when: fn (Throwable $e) => $this->causedByMysqlDeadlock($e),
            );
        }

        $this->success();
    }

    private function causedByMysqlDeadlock(Throwable $e): bool
    {
        do {
            if ($e instanceof PDOException && (int) ($e->errorInfo[1] ?? 0) === 1213) {
                return true;
            }

            if (str_contains($e->getMessage(), 'Deadlock found when trying to get lock')) {
                return true;
            }
        } while ($e = $e->getPrevious());

        return false;
    }
}
