<?php

declare(strict_types=1);

namespace App\Services\Order\Traits;

use App\Models\Callback;
use App\Models\Order;
use App\Services\Delegation\DnsResolver;
use App\Utils\IpUtil;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

trait ActionCallbackTrait
{
    private const CALLBACK_CONNECT_TIMEOUT_SECONDS = 5;

    private const CALLBACK_REQUEST_ATTEMPTS = 2;

    private const CALLBACK_REQUEST_TIMEOUT_SECONDS = 15;

    /** @var array<int, int> */
    private const CALLBACK_RETRYABLE_HTTP_STATUSES = [429, 502, 503, 504];

    /** @var array<string, mixed> */
    private array $callbackResponseMetadata = [];

    /**
     * 检查 URL 是否指向私有/内网地址（SSRF 防护，白名单制）
     *
     * 仅公网 IP 放行；私网/loopback/link-local/CGNAT/多播等保留段
     * 与解析失败一律拒绝（fail-closed），段清单见 IpUtil。
     */
    private function isPrivateUrl(string $url): bool
    {
        return $this->resolveCallbackTarget($url) === null;
    }

    /**
     * 解析回调地址，返回本次请求要固定连接的 IP。
     *
     * 检查和连接必须是同一个地址：只检查 A 记录、再让 curl 自己重新解析的话，中间可以被 DNS 重绑定，
     * 或被 AAAA 记录（::1、内网 IPv6）换成内网地址。私网/保留段与解析失败一律返回 null（fail-closed）。
     *
     * @return array{host: string, port: int, ip: string}|null
     */
    private function resolveCallbackTarget(string $url): ?array
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (! $host) {
            return null;
        }

        // IPv6 字面量 host 形如 [::1]
        $host = trim($host, '[]');
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $port = (int) (parse_url($url, PHP_URL_PORT) ?: ($scheme === 'https' ? 443 : 80));

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return IpUtil::isPrivateOrReserved($host) ? null : ['host' => $host, 'port' => $port, 'ip' => $host];
        }

        // 与原 gethostbyname 一致取第一条 A 记录；连接随后被固定到它，其余记录不会被用到
        $ip = app(DnsResolver::class)->ipv4Addresses($host)[0] ?? null;
        if ($ip === null || IpUtil::isPrivateOrReserved($ip)) {
            return null;
        }

        return ['host' => $host, 'port' => $port, 'ip' => $ip];
    }

    public function callback(int $orderId): void
    {
        $order = Order::with(['latestCert'])
            ->whereHas('latestCert', function ($query) {
                $query->whereIn('status', ['active', 'cancelled', 'revoked']);
            })
            ->where('id', $orderId)
            ->first();

        if (! $order) {
            $this->error('订单不存在');
        }

        $callback = Callback::where('user_id', $order->user_id)->where('status', 1)->first();

        if (! $callback) {
            $this->error('用户未启用回调');
        }

        // SSRF 防护：检查回调 URL 是否指向私有/内网地址，并把检查过的 IP 固定为实际连接地址
        $target = $this->resolveCallbackTarget($callback->url);
        if ($target === null) {
            $this->error('回调地址不允许指向内网');
        }

        // 考虑回调提供订单数据
        // 显式超时（不靠框架默认值）：回推下游是纯通知，跑在 TaskJob 事务内持 task 行锁，
        // 最坏耗时仍小于 worker --timeout 60s；框架升级或全局 Http::macro 改默认也不会静默退回无界阻塞。
        $response = $this->postCallback($callback->url, [
            'id' => $orderId,
            'token' => $callback->token,
        ], $target);

        $httpCode = $response->status();

        // 只有 HTTP 200 才进入兼容性业务判定；其他 2xx 仍维持历史行为，按失败处理。
        if ($httpCode !== 200) {
            $this->error('Http Status '.$httpCode, $this->callbackResponseMetadata);
        }

        $body = $response->body();
        // 兼容无法约束响应格式的第三方：HTTP 200 默认成功；仅当 JSON code 明确为数字 0
        // 或布尔 false 时判业务失败。字符串 "0"、缺少 code 及其他值均不改变 HTTP 200 结果。
        $payload = $response->json();
        $hasCodeAndMessage = is_array($payload)
            && array_key_exists('code', $payload)
            && array_key_exists('msg', $payload);
        if ($hasCodeAndMessage) {
            $this->callbackResponseMetadata['remote_code'] = $payload['code'];
            $this->callbackResponseMetadata['remote_msg'] = $payload['msg'];
        } else {
            // 对方不遵循 code/msg 结构时，保留 HTTP 200 的原始响应供排障。
            $this->callbackResponseMetadata['remote_response'] = $body;
        }

        $remoteCode = is_array($payload) && array_key_exists('code', $payload)
            ? $payload['code']
            : null;
        $explicitFailure = $remoteCode === false
            || ((is_int($remoteCode) || is_float($remoteCode)) && (float) $remoteCode === 0.0);
        if ($explicitFailure) {
            $message = $hasCodeAndMessage && is_scalar($payload['msg'])
                ? (string) $payload['msg']
                : '';
            $message = $message !== '' ? '回调方返回失败：'.$message : '回调方返回失败';
            $this->error($message, $this->callbackResponseMetadata);
        }

        $this->success($this->callbackResponseMetadata);
    }

    public function certumReviewCallback(Callback $callback, array $hint, bool $lookup, ?string &$reason = null): string
    {
        $url = $callback->url;
        $address = parse_url($url);
        $host = trim($address['host'] ?? '', '[]');
        parse_str($address['query'] ?? '', $query);
        if (($address['scheme'] ?? null) !== 'https' || $host === '' || isset($address['user']) || isset($address['fragment'])
            || array_intersect(['token', 'password', 'kind', 'delivery_key'], array_keys($query))) {
            $reason = 'unsafe_endpoint';

            return $lookup ? 'unknown' : 'failed_unreachable';
        }

        $literal = filter_var($host, FILTER_VALIDATE_IP) !== false;
        $ip = $literal ? $host : gethostbyname($host);
        if (! filter_var($ip, FILTER_VALIDATE_IP) || IpUtil::isPrivateOrReserved($ip)) {
            $reason = 'unsafe_endpoint';

            return $lookup ? 'unknown' : 'failed_unreachable';
        }

        $http = Http::withoutRedirecting()->timeout(self::CALLBACK_REQUEST_TIMEOUT_SECONDS)
            ->connectTimeout(self::CALLBACK_CONNECT_TIMEOUT_SECONDS)->withOptions(['proxy' => '']);
        if (! $literal) {
            $http->withOptions(['curl' => [CURLOPT_RESOLVE => [$host.':'.($address['port'] ?? 443).':'.$ip]]]);
        }
        $key = $hint['delivery_key'];
        if ($lookup) {
            // get 的第二个参数会覆盖原查询串，直接追加以保留业务参数的重复键和编码。
            $separator = match (true) {
                ! isset($address['query']) => '?',
                $address['query'] === '', str_ends_with($url, '&') => '',
                default => '&',
            };
            $params = http_build_query(['kind' => $hint['kind'], 'delivery_key' => $key], '', '&', PHP_QUERY_RFC3986);
            $response = $http->withHeaders(['TOKEN' => (string) $callback->token])->get($url.$separator.$params);
        } else {
            $response = $http->asForm()->withHeaders(['Idempotency-Key' => $key])->post($url, $hint + ['token' => (string) $callback->token]);
        }
        if ($response->status() !== 200) {
            $reason = 'downstream_http_'.$response->status();

            return ! $lookup && in_array($response->status(), [401, 403, 404, 405], true) ? 'failed_unreachable' : 'unknown';
        }
        $code = $response->json('code');
        if (in_array($code, [false, 0, 0.0, '0'], true)) {
            $reason = 'downstream_rejected';

            return $lookup ? 'unknown' : 'failed_unreachable';
        }
        $data = $response->json('data');
        if ($code === 1 && ($data['delivery_key'] ?? null) === $key && ($data['status'] ?? null) === 'stored') {
            return 'acknowledged';
        }

        $envelope = json_decode($response->body(), true);
        $nonJson = json_last_error() !== JSON_ERROR_NONE;
        $receiptFields = ['delivery_key', 'status'];
        $claimsReceipt = (is_array($data) && array_intersect($receiptFields, array_keys($data)))
            || (is_array($envelope) && array_intersect($receiptFields, array_keys($envelope)));
        if (! $lookup && ! $claimsReceipt && ($code === 1 || $nonJson)) {
            return 'legacy_ack';
        }
        $reason = 'receipt_unverified';

        return 'unknown';
    }

    /**
     * @param  array{host: string, port: int, ip: string}|null  $target  resolveCallbackTarget 的结果
     */
    private function postCallback(string $url, array $data, ?array $target = null): Response
    {
        $startedAt = hrtime(true);
        $attempts = 0;
        $this->callbackResponseMetadata = [];

        // 域名回调把连接固定到已检查的 IP（重试同样生效）：curl 不再自行解析，DNS 重绑定和 AAAA 记录都换不掉对端。
        // IP 字面量本身就是对端，无需固定。
        $pinned = $target !== null && $target['host'] !== $target['ip']
            ? ['curl' => [CURLOPT_RESOLVE => [$target['host'].':'.$target['port'].':'.$target['ip']]]]
            : [];

        try {
            $response = Http::asForm()
                ->withOptions($pinned)
                ->timeout(self::CALLBACK_REQUEST_TIMEOUT_SECONDS)
                ->connectTimeout(self::CALLBACK_CONNECT_TIMEOUT_SECONDS)
                // 初始 URL 已做公网校验；禁止跟随重定向，防止对方 30x 跳转到内网绕过 SSRF 防线。
                ->withoutRedirecting()
                ->beforeSending(function (Request $request) use (&$attempts) {
                    $attempts++;
                })
                // 回调运行于 TaskJob 的 60s 窗口内：两次各 15s + 1~3s 退避，最坏约 33s。
                // 只补发连接异常及明确的瞬态 HTTP 状态，400/401/404/500 等永久或不确定错误不重试。
                ->retry(
                    self::CALLBACK_REQUEST_ATTEMPTS,
                    static fn () => random_int(1000, 3000),
                    static fn (?Throwable $e) => $e instanceof ConnectionException
                        || ($e instanceof RequestException
                            && in_array($e->response->status(), self::CALLBACK_RETRYABLE_HTTP_STATUSES, true)),
                    throw: false,
                )
                ->post($url, $data);

            $this->callbackResponseMetadata = $this->buildCallbackResponseMetadata(
                $response,
                $attempts,
                $startedAt,
            );

            return $response;
        } catch (ConnectionException) {
            $this->callbackResponseMetadata = [
                'request_attempts' => $attempts,
                'duration_ms' => $this->elapsedMilliseconds($startedAt),
            ];
            $this->error('回调地址暂时无法连接', $this->callbackResponseMetadata);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function buildCallbackResponseMetadata(Response $response, int $attempts, int $startedAt): array
    {
        $body = $response->body();
        $metadata = [
            'http_status' => $response->status(),
            'request_attempts' => $attempts,
            'duration_ms' => $this->elapsedMilliseconds($startedAt),
            'response_length' => strlen($body),
            'response_sha256' => hash('sha256', $body),
        ];

        $contentType = $response->header('Content-Type');
        if ($contentType !== '') {
            $metadata['content_type'] = mb_substr($contentType, 0, 100);
        }

        $retryAfter = $response->header('Retry-After');
        if ($retryAfter !== '') {
            $metadata['retry_after'] = mb_substr($retryAfter, 0, 100);
        }

        return $metadata;
    }

    private function elapsedMilliseconds(int $startedAt): float
    {
        return round((hrtime(true) - $startedAt) / 1_000_000, 1);
    }
}
