<?php

declare(strict_types=1);

namespace App\Services\Order\Api\default;

use App\Models\CaLog;
use App\Services\LogBuffer;
use App\Services\Order\Document\ReviewSource;
use App\Utils\LogScrubber;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

class Sdk
{
    private const LOCK_TIMEOUT_BUDGET = 45;

    private const MIN_INLINE_SUBMIT_BUDGET = 35;

    private const REFER_RECOVERY_PENDING_PREFIX = 'refer_recovery_pending:';

    private const REFER_RECOVERY_PENDING_TTL_HOURS = 24;

    /**
     * 获取产品
     */
    public function getProducts(string $brand = '', string $code = ''): array
    {
        // 30s：FPM 同步入口（Admin 导入产品），防上游挂时 worker 永久 hang
        return $this->call('get-products', ['brand' => $brand, 'code' => $code], 'get', 30);
    }

    /**
     * 获取订单
     */
    public function getOrders(int $page = 1, int $pageSize = 100, $status = 'active'): array
    {
        // 30s：防上游挂时 worker 永久 hang
        return $this->call('get-orders', ['page' => $page, 'page_size' => $pageSize, 'status' => $status], 'get', 30);
    }

    /**
     * 申请证书
     */
    public function new(array $params): array
    {
        // 单次直接提交 45s；常规提交走 submitByReferId 的组合预算。
        return $this->call('new', $params, 'post', 45);
    }

    /**
     * 续费证书
     */
    public function renew(array $params): array
    {
        return $this->call('renew', $params, 'post', 45);
    }

    /**
     * 重新颁发
     */
    public function reissue(array $params): array
    {
        return $this->call('reissue', $params, 'post', 45);
    }

    /**
     * 按 refer_id 直接提交，仅在冲突或结果不确定的失败时按需反查认领；
     * 若前次提交耗满 45 秒超时导致结果未决，下次重试在新锁预算内优先按 refer_id 反查，
     * 避免缩短慢速 CA（如 Certum）的 45 秒单次提交超时，也避免重复向慢速上游 POST。
     */
    public function submitByReferId(string $action, array $params): array
    {
        if (! in_array($action, ['new', 'renew', 'reissue'], true) || empty($params['refer_id'])) {
            return ['code' => 0, 'msg' => '提交类型或 Refer id 无效'];
        }

        $referId = (string) $params['refer_id'];
        $startedAt = $this->now();
        $submitTimeout = self::LOCK_TIMEOUT_BUDGET;

        $pending = $this->getPendingReferRecovery($referId);
        if ($pending !== null) {
            $precheck = $this->precheckPendingReferId($referId, $pending, $params, $startedAt);
            if ($precheck !== null) {
                return $precheck;
            }
            $submitTimeout = $this->remainingLockBudget($startedAt);
            if ($submitTimeout < self::MIN_INLINE_SUBMIT_BUDGET) {
                return ['code' => 0, 'msg' => '上游连接超时，请稍后重试'];
            }
        }

        $result = $this->call($action, $params, 'post', $submitTimeout);
        if (($result['code'] ?? 0) === 1) {
            $this->clearPendingReferRecovery($referId);

            return $result;
        }

        if (! $this->shouldRecoverByReferId($result)) {
            return $result;
        }

        return $this->recoverByReferId($params, $result, $startedAt);
    }

    /**
     * 前次提交因 45s 读超时或网关异常中断时，本轮在新 45s 锁预算内按全额预算执行反查与认领：
     * - 若前轮已反查出 order_id（但 get 超时），本轮跳过反查、直接用完整 45s 预算执行 get 认领；
     * - 反查使用完整 45s 上限（兼容慢速 CA 反查），命中 order_id 即先缓存再按剩余预算 get 认领；
     * - 明确 Refer id not found：清除待核查标记；若剩余预算充足（≥35s）则同轮继续 POST，否则交下轮用满 45s POST。
     */
    private function precheckPendingReferId(string $referId, array $pending, array $params, float $startedAt): ?array
    {
        $cachedOrderId = $pending['order_id'] ?? null;
        if (is_string($cachedOrderId) || is_int($cachedOrderId)) {
            $lookup = ['code' => 1, 'data' => ['order_id' => $cachedOrderId]];
        } else {
            $lookup = $this->call('get-order-id-by-refer-id', ['refer_id' => $referId], 'get', self::LOCK_TIMEOUT_BUDGET);
            if (($lookup['code'] ?? 0) !== 1) {
                if (($lookup['msg'] ?? '') === 'Refer id not found') {
                    $this->clearPendingReferRecovery($referId);

                    return null;
                }

                return $lookup;
            }
            $foundId = $lookup['data']['order_id'] ?? null;
            if ((is_string($foundId) || is_int($foundId)) && $foundId !== '' && $foundId !== 0) {
                $this->markPendingReferRecovery($referId, $foundId);
            }
        }

        $claimed = $this->claimRecoveredOrder($lookup, $params, $startedAt);
        if ($claimed === null) {
            return ['code' => 0, 'msg' => '上游连接超时，请稍后重试'];
        }
        if (($claimed['code'] ?? 0) === 1 || ! $this->isTransientFailure($claimed)) {
            $this->clearPendingReferRecovery($referId);
        }

        return $claimed;
    }

    /**
     * 判断提交失败是否属于 refer_id 冲突（旧上游拒绝重复提交或并发唯一索引 409）。
     */
    private function isReferIdConflict(array $result): bool
    {
        $msg = is_string($result['msg'] ?? null) ? $result['msg'] : '';

        return stripos($msg, 'refer id already exists') !== false
            || $msg === 'Http status code 409'
            || ! empty($result['errors']['refer_id']);
    }

    private function isTransientFailure(array $result): bool
    {
        $msg = is_string($result['msg'] ?? null) ? $result['msg'] : '';

        return in_array($msg, [
            '上游连接超时，请稍后重试',
            '上游请求失败，请稍后重试',
            'Http status code 502',
            'Http status code 503',
            'Http status code 504',
        ], true);
    }

    /**
     * 仅在 refer_id 冲突或结果不确定的传输/网关异常时按需反查恢复，
     * 避免常规首次提交和明确业务/鉴权/WAF 拒绝触发无意义的 get-order-id-by-refer-id。
     */
    private function shouldRecoverByReferId(array $result): bool
    {
        return $this->isReferIdConflict($result) || $this->isTransientFailure($result);
    }

    /**
     * 按 refer_id 反查并认领已受理订单；遵守 45s 锁内墙钟预算与 CSR 一致性校验。
     * 若锁内预算已耗尽（如慢速 CA 在 45s 读超时），记录待核查标记交由下轮重试优先反查。
     */
    private function recoverByReferId(array $params, array $submitResult, float $startedAt): array
    {
        $referId = (string) $params['refer_id'];
        $isConflict = $this->isReferIdConflict($submitResult);
        $remaining = $this->remainingLockBudget($startedAt);
        if ($remaining < 2) {
            $this->markPendingReferRecovery($referId);

            return $submitResult;
        }

        $lookupTimeout = $remaining - 1;
        $lookup = $this->call('get-order-id-by-refer-id', ['refer_id' => $referId], 'get', $lookupTimeout);
        if (($lookup['code'] ?? 0) !== 1) {
            if (($lookup['msg'] ?? '') === 'Refer id not found') {
                $this->clearPendingReferRecovery($referId);

                return $submitResult;
            }
            if ($this->isTransientFailure($lookup)) {
                $this->markPendingReferRecovery($referId);
            }
            if (! $isConflict) {
                $this->markPendingReferRecovery($referId);

                return $submitResult;
            }

            return $lookup;
        }

        $foundId = $lookup['data']['order_id'] ?? null;
        $validFoundId = (is_string($foundId) || is_int($foundId)) && $foundId !== '' && $foundId !== 0 ? $foundId : null;

        $claimed = $this->claimRecoveredOrder($lookup, $params, $startedAt);
        if ($claimed === null) {
            $this->markPendingReferRecovery($referId, $validFoundId);

            return $submitResult;
        }
        if (($claimed['code'] ?? 0) === 1 || ! $this->isTransientFailure($claimed)) {
            $this->clearPendingReferRecovery($referId);
        } else {
            $this->markPendingReferRecovery($referId, $validFoundId);
        }

        return $claimed;
    }

    /**
     * 根据反查命中的 order_id 拉取详情并校验可认领状态与 CSR；预算不足返回 null。
     */
    private function claimRecoveredOrder(array $lookup, array $params, float $startedAt): ?array
    {
        $apiId = $lookup['data']['order_id'] ?? null;
        if ((! is_string($apiId) && ! is_int($apiId)) || ! $apiId) {
            return ['code' => 0, 'msg' => '上游反查未返回订单号'];
        }

        $remainingForGet = $this->remainingLockBudget($startedAt);
        if ($remainingForGet < 1) {
            return null;
        }

        $result = $this->get($apiId, $remainingForGet);
        if (($result['code'] ?? 0) !== 1) {
            return $result;
        }
        if (! in_array($result['data']['status'] ?? null, ['processing', 'approving', 'active'], true)) {
            return ['code' => 0, 'msg' => '上游订单状态不可认领，请联系管理员'];
        }

        // 反查不能绕过原提交入口对同 refer_id 的 CSR 一致性约束。
        $normalizeCsr = fn (string $csr) => trim(str_replace("\r\n", "\n", $csr));
        if (! empty($params['csr']) && $normalizeCsr($params['csr']) !== $normalizeCsr($result['data']['csr'] ?? '')) {
            return ['code' => 0, 'msg' => '上游申请 CSR 不一致，请联系管理员'];
        }

        $result['data']['order_id'] = $apiId;
        $result['recovered'] = true;

        return $result;
    }

    /**
     * @return array{order_id: string|int|null}|null
     */
    private function getPendingReferRecovery(string $referId): ?array
    {
        try {
            $cached = Cache::store('runtime')->get(self::REFER_RECOVERY_PENDING_PREFIX.$referId);
            if ($cached === true) {
                return ['order_id' => null];
            }
            if (is_array($cached)) {
                return ['order_id' => $cached['order_id'] ?? null];
            }

            return null;
        } catch (Throwable) {
            return null;
        }
    }

    private function markPendingReferRecovery(string $referId, string|int|null $orderId = null): void
    {
        try {
            if ($orderId === null) {
                $existing = $this->getPendingReferRecovery($referId);
                $orderId = $existing['order_id'] ?? null;
            }
            Cache::store('runtime')->put(
                self::REFER_RECOVERY_PENDING_PREFIX.$referId,
                ['order_id' => $orderId],
                now()->addHours(self::REFER_RECOVERY_PENDING_TTL_HOURS),
            );
        } catch (Throwable) {
            // 缓存异常不影响主提交返回
        }
    }

    private function clearPendingReferRecovery(string $referId): void
    {
        try {
            Cache::store('runtime')->forget(self::REFER_RECOVERY_PENDING_PREFIX.$referId);
        } catch (Throwable) {
            // 缓存异常不影响主提交返回
        }
    }

    private function remainingLockBudget(float $startedAt): int
    {
        $elapsed = max(0.0, $this->now() - $startedAt);

        return max(0, self::LOCK_TIMEOUT_BUDGET - (int) ceil($elapsed));
    }

    /**
     * 取消证书
     */
    public function cancel(string|int $apiId): array
    {
        return $this->call('cancel', ['order_id' => $apiId], 'post', 45);
    }

    /**
     * 重新验证
     */
    public function revalidate(string|int $apiId): array
    {
        // 30s：FPM 同步入口（用户重新验证），防上游挂拖死 worker
        return $this->call('revalidate', ['order_id' => $apiId], 'post', 30);
    }

    /**
     * 修改验证方法
     */
    public function updateDCV(string|int $apiId, string $method): array
    {
        // 30s：FPM 同步入口（用户改验证方法），防上游挂拖死 worker
        return $this->call('update-dcv', ['order_id' => $apiId, 'method' => $method], 'post', 30);
    }

    /**
     * 获取订单信息
     */
    public function get(string|int $apiId, ?int $timeout = 30): array
    {
        // $timeout：默认 30s（sync 等锁外 FPM 入口，防上游挂拖死 worker；参数保留以备其它锁外调用按需收紧）
        return $this->call('get', ['order_id' => $apiId], 'get', $timeout);
    }

    public function reviewRead(array $query, string $source): ?Response
    {
        $settings = get_system_setting('ca');
        $url = rtrim((string) ($settings['url'] ?? ''), '/');
        $token = (string) ($settings['token'] ?? '');
        if ($token === '' || ReviewSource::identityForUrl($url) !== $source) {
            return null;
        }

        return Http::acceptJson()->withToken($token)->withoutRedirecting()
            ->connectTimeout(5)->timeout(20)->get($url.'/review-events', $query);
    }

    /**
     * 上传文档（使用 JSON 发送，避免 base64 被 URL-encoded 二次膨胀）
     */
    public function uploadDocument(string|int $apiId, array $data): array
    {
        // 上游按 order_id 定位订单（= 本系统下发给下游的 api_id），线协议字段名不变
        // 55s：单文件 ≤5MB（控制器 max:5120 + base64 硬拒），base64 ~6.7MB 正常网络 <10s，55s 绰绰有余。
        // 取 55（< worker --timeout 60）：让 Guzzle 自己在 55s 干净断（catch→backoff 重试），
        // 而非被 worker 的 SIGALRM 在 60s 硬杀进程（靠 retry_after 300s 才复活）。原 120s 永远吃不满、且会误导。
        return $this->call('upload-document', ['order_id' => $apiId] + $data, 'json', 55);
    }

    /**
     * 发送 SimplySign 重新激活邮件（仅 Certum 代码签名/文档签名，10 分钟内限一次）
     */
    public function regainAccess(string|int $apiId): array
    {
        // 180s：上游需经 Certum 面板登录（最多 3 跳）+ 查询 + 提交（每跳 30s + 登录锁等待），锁外 FPM 同步调用。
        $result = $this->call('regain-access', ['order_id' => $apiId], 'post', 180);

        if (($result['code'] ?? 0) !== 1 && $this->isDeliveryUnknown($result)) {
            $result['delivery_unknown'] = true;
        }

        return $result;
    }

    /**
     * 判断上游发送结果是否未知（超时、连接异常、5xx 或非 JSON 响应时上游可能已发信）
     */
    private function isDeliveryUnknown(array $result): bool
    {
        $msg = is_string($result['msg'] ?? null) ? $result['msg'] : '';

        return in_array($msg, [
            '上游连接超时，请稍后重试',
            '上游请求失败，请稍后重试',
            'No return code',
        ], true) || preg_match('/^Http status code 5\d{2}$/', $msg) === 1;
    }

    /**
     * 提交接口请求
     */
    protected function call(string $uri, array $data = [], $method = 'post', ?int $timeout = null): array
    {
        // ca.url 未配置时 get_system_setting 返回 null；(string) 强转为 '' 走下方优雅兜底，避免 strict_types 下 rtrim(null) 抛 TypeError（对齐 Acme Sdk）
        $apiUrl = rtrim((string) get_system_setting('ca', 'url'), '/');
        $apiToken = get_system_setting('ca', 'token');

        if (! $apiUrl || ! $apiToken) {
            return ['code' => 0, 'msg' => 'Api url or token is not set'];
        }

        $url = $apiUrl.'/'.$uri;

        // 锁内调用（commit 下单 new/renew/reissue / cancel）传入 $timeout，限制持锁时长 < innodb_lock_wait_timeout(默认 50s)，
        // 否则上游慢/挂时持锁无限，并发访问同一订单行的 for update 会报 1205 锁等待超时。
        // 取值：submitByReferId 按 45s 墙钟预算先直接提交，仅冲突/不确定失败时用剩余预算反查与读取；单独下单/cancel 45s，留 5s 写库裕度。
        // 锁外调用也设超时上限防 FPM worker 被上游挂死永久占用（max_execution_time 不计 socket 阻塞）：
        // 重发激活邮件 180s（上游经 Certum 面板登录最多 3 跳 + 查询 + 提交）、文档上传 55s（对齐 worker --timeout 60，
        // 让 Guzzle 先干净断）、其他查询/操作（sync get / getProducts / getOrders / revalidate / updateDCV）30s。
        // $timeout=null 才不限时（当前已无此调用，留作扩展通道）。
        // connect_timeout 统一封顶 10s（连接子阶段，总时长仍受 $timeout 限）。
        // manager 是多级代理：上游可能是任意深度的另一个 manager，网络路径/DNS/地域全不可控，
        // 按"不可控上游"处理，从早期 3s 放宽到 10s（对齐 callback 的 connectTimeout(10)）。
        // 10s < innodb_lock_wait_timeout(50s)，不破坏 1205 防护（总 timeout 45s 封顶不变，connect 不叠加）；
        // 黑洞上游失败慢一点，换多级链路的连接宽容，是有意取舍。
        $clientConfig = [];
        if ($timeout !== null) {
            $clientConfig['connect_timeout'] = min(10, $timeout);
            $clientConfig['timeout'] = $timeout;
        }
        $client = $this->makeClient($clientConfig);
        $startTime = microtime(true);
        try {
            $options = [
                'headers' => [
                    'Accept' => 'application/json',
                    'Authorization' => 'Bearer '.$apiToken,
                ],
                'http_errors' => false,
            ];
            if ($method === 'get') {
                $options['query'] = $data;
            } elseif ($method === 'json') {
                $method = 'post';
                $options['json'] = $data;
            } else {
                $options['form_params'] = $data;
            }
            $response = $client->request($method, $url, $options);
        } catch (ConnectException) {
            // 连接失败 / 超时（含 cURL 28）：写 ca_logs 供排障，对外只给通用文案，避免再刷 error_logs。
            $result = ['code' => 0, 'msg' => '上游连接超时，请稍后重试'];
            // 超时也记一条 ca_logs（status_code=0）——超时正是「耗时」最有诊断价值的场景，
            // 否则上游变慢/挂起在 ca_logs 里完全不可见（duration≈timeout 秒）
            $this->logCall($apiUrl, $uri, $data, $result, 0, $startTime);

            return $result;
        } catch (GuzzleException) {
            // 其余 Guzzle 异常同样进入 ca_logs，避免同一次上游失败在 error_logs 重复出现。
            $result = ['code' => 0, 'msg' => '上游请求失败，请稍后重试'];
            $this->logCall($apiUrl, $uri, $data, $result, 0, $startTime);

            return $result;
        }

        $rawBody = $response->getBody()->getContents();
        $decoded = json_decode($rawBody, true);
        $result = is_array($decoded) ? $decoded : null;

        $httpStatusCode = $response->getStatusCode();

        // 非 JSON 响应（如 Nginx WAF 403 / 502 HTML 页）先清洗非 UTF-8 字节再截断，避免 ca_logs JSON 编码失败或记为 null。
        $logResponse = $result;
        if ($logResponse === null && trim($rawBody) !== '') {
            $cleanBody = mb_scrub(trim($rawBody), 'UTF-8');
            $logResponse = ['content' => mb_substr($cleanBody, 0, 500, 'UTF-8')];
        }

        $this->logCall($apiUrl, $uri, $data, $logResponse, $httpStatusCode, $startTime);

        // Http 状态码 200 为成功
        if ($httpStatusCode == 200) {
            if (! isset($result['code'])) {
                return ['code' => 0, 'msg' => 'No return code'];
            }

            // cancel 时，如果订单已取消，则返回成功
            if ($uri === 'cancel' && isset($result['msg']) && $result['msg'] == '订单已取消') {
                return ['code' => 1];
            }

            // 错误信息为余额不足时，返回系统内部错误
            if ($result['code'] === 0 && is_string($result['msg'] ?? null) && str_contains($result['msg'], '余额不足')) {
                $result['msg'] = '系统内部错误，请联系管理员';
            }

            if ($result['code'] != 1) {
                return ['code' => 0, 'msg' => $result['msg'] ?? 'Unknown error', 'errors' => $result['errors'] ?? null];
            }
        } else {
            return ['code' => 0, 'msg' => 'Http status code '.$httpStatusCode];
        }

        return $result;
    }

    /**
     * 写入一条 ca_logs（含请求耗时）。成功 / 超时 / 失败各路径统一经此写入，
     * duration = now - $startTime（秒，与 ACME Sdk 一致）；params/response 经 LogScrubber 脱敏（不泄露内部 URL）。
     */
    private function logCall(string $apiUrl, string $uri, array $data, ?array $result, int $httpStatusCode, float $startTime): void
    {
        LogBuffer::add(CaLog::class, [
            'url' => $apiUrl,
            'api' => $uri,
            'params' => LogScrubber::scrub($data),
            'response' => LogScrubber::scrubResponse($result),
            'status_code' => $httpStatusCode,
            'status' => intval($result['code'] ?? 0) === 1 ? 1 : 0,
            'duration' => round(microtime(true) - $startTime, 3),
        ]);
    }

    /**
     * 创建 Guzzle 客户端（注入缝：测试可覆盖以捕获 config / 注入 MockHandler）。
     */
    protected function makeClient(array $config = []): Client
    {
        return new Client($config);
    }

    /**
     * 当前时间戳（秒，注入缝：测试可覆盖以精确验证锁内 45s 墙钟预算）。
     */
    protected function now(): float
    {
        return microtime(true);
    }
}
