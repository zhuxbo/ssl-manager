<?php

declare(strict_types=1);

namespace App\Services\Order\Utils;

use App\Models\Order;
use App\Services\Delegation\DnsResolver;
use App\Traits\ApiResponseStatic;
use App\Utils\IpUtil;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\StreamInterface;

class VerifyUtil
{
    use ApiResponseStatic;

    /** 本地读取 DCV 验证文件时最多接收的字节数 */
    private const LOCAL_VALIDATION_BODY_LIMIT = 8192;

    /**
     * 获取验证工具URLs
     */
    private static function getDnsToolsUrls(): array
    {
        $urls = get_system_setting('site', 'dnsTools');

        if (! is_array($urls)) {
            return [];
        }

        return array_values(array_filter(array_map(
            fn (mixed $url): ?string => is_string($url) && trim($url) !== '' ? trim($url) : null,
            $urls,
        )));
    }

    /**
     * 验证域名DNS记录，支持故障转移
     */
    private static function verifyDomains(string $ca, string $domains): array
    {
        // CAA 仅适用于 DNS 域名。dnsTools 的 issue-verify 会把 IPv6 冒号去掉后按普通域名误判，
        // 因此在调用边界同时跳过 IPv4/IPv6；纯 IP 订单无需发起远程 CAA 检查。
        $domains = array_values(array_filter(
            array_map('trim', explode(',', $domains)),
            fn (string $domain) => $domain !== ''
                && ! filter_var($domain, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_IPV6),
        ));

        if ($domains === []) {
            return ['code' => 1, 'data' => null];
        }

        foreach (self::getDnsToolsUrls() as $url) {
            try {
                $response = Http::withoutVerifying()
                    ->timeout(3)
                    ->asJson()
                    ->post($url.'/api/domain/issue-verify', [
                        'brand' => $ca,
                        'domains' => implode(',', $domains),
                    ]);

                if ($response->failed()) {
                    continue;
                }

                $result = $response->json();
                if (! is_array($result)) {
                    continue;
                }

                return $result;
            } catch (ConnectionException) {
                continue; // 尝试下一个API
            }
        }

        // 如果所有API都失败，返回成功信息，忽略验证
        return ['code' => 1, 'data' => null];
    }

    /**
     * 验证订单域名是否能签发
     */
    public static function issueVerify(array $order_ids): void
    {
        // 查询符合条件的订单
        $orders = Order::with(['latestCert', 'product'])
            ->whereHas('latestCert', fn ($query) => $query->where('status', 'unpaid')
                ->orWhere(fn ($freeReissue) => $freeReissue->where('status', 'pending')
                    ->where('action', 'reissue')->where('amount', 0)))
            ->whereIn('id', $order_ids)
            ->get();

        if ($orders->isEmpty()) {
            return;
        }

        $resultErrors = [];
        $lastErrorMsg = '域名签发验证失败，请联系管理员';

        // 遍历订单进行验证
        foreach ($orders as $order) {
            // 如果产品类型不是 SSL，则跳过验证
            if ($order->product->product_type !== 'ssl') {
                continue;
            }

            // 检查必要字段是否存在
            if (empty($order->product->ca) || empty($order->latestCert->alternative_names)) {
                continue;
            }

            $result = self::verifyDomains($order->product->ca, $order->latestCert->alternative_names);

            // 如果验证返回了错误信息
            if ($result['code'] == 0) {
                $lastErrorMsg = $result['msg'] ?? $lastErrorMsg;
                $errors = [];
                foreach ($result['errors'] as $error) {
                    if ($error['valid'] === false) {
                        $errors[$error['display_domain']]['说明'] = $error['message'];
                        $errors[$error['display_domain']]['错误'] = $error['errors'];
                    }
                }
                $resultErrors[] = $errors;
            }
        }

        empty($resultErrors) || self::error($lastErrorMsg, $resultErrors);
    }

    /**
     * 验证域名验证记录，支持故障转移（F2-1）。
     *
     * 迁移到 Laravel Http facade（原裸 Guzzle 无法被 Http::fake 拦截、兜底不可测）。
     * 迁移非行为等价，按逐差异对齐：Guzzle 默认对 4xx/5xx 抛异常 → 故障转移，Laravel Http 默认不抛，
     * 故循环内显式 `$response->failed()` continue，保「错误状态码也转移」；连接级异常改 catch ConnectionException。
     *
     * dnsTools 可选：未配置时直接在本机检测；已配置时依次尝试各节点，均未通过再回落本机。
     * 本机检测不缓存结果，每次调用都重新查询。
     *
     * dnsTools 节点均未通过时在本机兜底：
     *  - 本地命中期望值 → code=1（走既有 revalidate 自愈）；仅全部节点不可达时带 dns_tools_down。
     *  - TXT/CNAME 经 DnsResolver 核对；file/http/https 直接读取公网验证文件并核对内容。
     *  - 不可判定（含邮箱验证、本地未命中或外联失败）→ code=0 + dns_tools_down=true（触发连续 N 建 sync 安全网）。
     * dnsTools 有节点应答时不打 dns_tools_down 标记；本地也未命中时保留最后一个远端失败诊断。
     */
    public static function verifyValidation(array $validation, ?string $ca = null, bool $single = false, array $dcv = [], string $domains = ''): array
    {
        $urls = self::getDnsToolsUrls();
        if (in_array(strtolower($dcv['method'] ?? $validation[0]['method'] ?? ''), ['cname', 'txt'], true)) {
            return DnsValidation::verify($validation, $ca ?? '', $single, $dcv, $domains, $urls);
        }
        if (empty($urls)) {
            return self::localValidationResult($validation, '本地 DCV 验证未通过');
        }

        $lastError = '';
        $lastRemoteFailure = null;
        foreach ($urls as $url) {
            try {
                $response = Http::withoutVerifying() // 关闭 SSL 证书验证（对齐原 verify:false）
                    ->timeout(3) // 3 秒超时（对齐原 timeout:3.0）
                    ->asJson()
                    ->post($url.'/api/dcv/verify', $validation);

                // 4xx/5xx 视为节点降级 → 故障转移到下一节点（对齐原 Guzzle throw-on-error 语义，
                // 否则会误采信 5xx 节点的响应体）
                if ($response->failed()) {
                    $lastError = 'HTTP '.$response->status();
                    Log::error('DNS Tools API 返回错误状态码', ['url' => $url, 'status' => $response->status()]);

                    continue;
                }

                $result = $response->json();

                if (! is_array($result)) {
                    Log::error('DNS Tools API 返回无效 JSON', ['url' => $url]);
                    $lastError = 'API 返回无效数据';

                    continue;
                }

                $normalizedResult = [
                    'code' => $result['code'] ?? 0,
                    'msg' => $result['msg'] ?? '',
                    'errors' => $result['errors'] ?? [],
                ];

                if ($normalizedResult['code'] == 1) {
                    return $normalizedResult;
                }

                // 该节点有应答但可能仍受 DNS 负缓存影响：记录结果后继续轮询其余节点，最后用本地解析复核。
                $lastRemoteFailure = $normalizedResult;
            } catch (ConnectionException $e) {
                // 仅连接级异常做节点故障转移；其余罕见 Guzzle 异常（如重定向环）逸出本方法，
                // 交 ValidateCommand 外层 catch(Throwable) 兜底：该单本轮跳过、next_check_at 不前移、下轮重试
                $lastError = $e->getMessage();
                Log::error('DNS Tools API 请求失败', [
                    'url' => $url,
                    'error' => $e->getMessage(),
                ]);

                continue; // 尝试下一个API
            }
        }

        $localResult = self::localValidationResult(
            $validation,
            'DNS Tools API 请求失败: '.$lastError,
            dnsToolsDown: $lastRemoteFailure === null,
        );

        if ($localResult['code'] == 1 || $lastRemoteFailure === null) {
            return $localResult;
        }

        // 至少一个节点给出明确未通过且本地也未命中：保留远端诊断，不标记基础设施故障。
        return $lastRemoteFailure;
    }

    /**
     * 本地 DCV 检测结果。仅已配置 dnsTools 且全部节点不可达时附带 dns_tools_down=true，
     * 供 sync 安全网计数；未配置时是正常的纯本地模式。
     *
     * @param  string  $failureMsg  不可判定时的错误文案
     */
    private static function localValidationResult(
        array $validation,
        string $failureMsg,
        bool $dnsToolsDown = false,
    ): array {
        $local = $validation !== [];
        foreach ($validation as $item) {
            $method = strtolower($item['method'] ?? '');
            if (! in_array($method, ['file', 'http', 'https'], true) || ! self::verifyFileValidationLocal($item, $method)) {
                $local = false;
                break;
            }
        }

        if ($local === true) {
            // 本地 DNS 确认有效 → 走既有 revalidate 自愈（CA 权威复核，本地 false-pass 仅多一次 revalidate、不误签）
            $result = [
                'code' => 1,
                'msg' => $dnsToolsDown ? '本地 DCV 兜底验证通过' : '本地 DCV 验证通过',
                'errors' => [],
            ];
        } else {
            // 不可判定（含邮箱验证、本地未命中或外联失败）→ code=0，等待下轮或 CA 同步复核。
            $result = ['code' => 0, 'msg' => $failureMsg];
        }

        if ($dnsToolsDown) {
            $result['dns_tools_down'] = true;
        }

        return $result;
    }

    /**
     * 本机读取 HTTP DCV 文件并核对内容。
     *
     * file 是历史的协议无关方法，生成 link 时为 //domain/path，按 HTTP、HTTPS 顺序尝试；
     * 显式 http/https 方法只请求对应协议。任何失败均返回 false（不可判定），不制造 false-negative。
     */
    public static function verifyFileValidationLocal(array $item, string $method): bool
    {
        $link = trim((string) ($item['link'] ?? ''));
        $expected = (string) ($item['content'] ?? '');
        $domain = strtolower(rtrim(ltrim((string) ($item['domain'] ?? ''), '*.'), '.'));

        if ($link === '' || $expected === '' || $domain === '') {
            return false;
        }

        if (str_starts_with($link, '//')) {
            $urls = $method === 'file' ? ['http:'.$link, 'https:'.$link] : [$method.':'.$link];
        } else {
            $urls = [$link];
        }

        foreach ($urls as $url) {
            $requestOptions = self::publicValidationRequestOptions($url, $domain, $method);
            if ($requestOptions === null) {
                continue;
            }

            try {
                $response = Http::withoutVerifying()
                    ->connectTimeout(3)
                    ->timeout(5)
                    ->withHeaders([
                        'Cache-Control' => 'no-cache, no-store, max-age=0',
                        'Pragma' => 'no-cache',
                    ])
                    ->withOptions($requestOptions)
                    ->get($url);

                if ($response->status() !== 200) {
                    continue;
                }

                $actual = self::readLimitedBody($response->toPsrResponse()->getBody(), self::LOCAL_VALIDATION_BODY_LIMIT);
                if ($actual === null) {
                    continue;
                }

                if (hash_equals(
                    self::normalizeValidationFileContent($expected),
                    self::normalizeValidationFileContent($actual)
                )) {
                    return true;
                }
            } catch (\Throwable $e) {
                Log::warning('本地文件验证请求失败', [
                    'host' => parse_url($url, PHP_URL_HOST),
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return false;
    }

    /**
     * 有界读取流式响应。单次 StreamInterface::read() 允许返回少于请求长度的数据，
     * 必须循环到 EOF；超过上限返回 null，避免为验证文件无界占用内存。
     */
    private static function readLimitedBody(StreamInterface $body, int $limit): ?string
    {
        $content = '';

        while (! $body->eof()) {
            $chunk = $body->read(min(8192, $limit + 1 - strlen($content)));
            if ($chunk === '') {
                break;
            }

            $content .= $chunk;
            if (strlen($content) > $limit) {
                return null;
            }
        }

        return $content;
    }

    /**
     * 校验 DCV URL 并生成请求选项。域名的 A 记录必须全部为公网地址，连接固定到第一个已检查的 IP
     * （curl 不再自行解析，DNS 重绑定和 AAAA 记录都换不掉对端）。禁止重定向，避免公网 URL 302 到内网。
     */
    private static function publicValidationRequestOptions(string $url, string $domain, string $method): ?array
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(rtrim(trim((string) ($parts['host'] ?? ''), '[]'), '.'));
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        $allowedSchemes = $method === 'file' ? ['http', 'https'] : [$method];

        if (! in_array($scheme, $allowedSchemes, true)
            || $host === ''
            || $host !== $domain
            || isset($parts['user'])
            || isset($parts['pass'])
            || ! in_array($port, [80, 443], true)) {
            return null;
        }

        // 地址固定只对 curl 生效；没有 curl 扩展时无法保证连到已检查的 IP，直接判定不可验证
        if (! defined('CURLOPT_XFERINFOFUNCTION')) {
            return null;
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return IpUtil::isPrivateOrReserved($host) ? null : self::boundedCurlOptions([]);
        }

        $addresses = app(DnsResolver::class)->ipv4Addresses($host);
        if ($addresses === []) {
            return null;
        }

        foreach ($addresses as $address) {
            if (IpUtil::isPrivateOrReserved($address)) {
                return null;
            }
        }

        // 连接固定到已检查的第一个 IP：curl 不再自行解析域名（含 AAAA 记录），DNS 重绑定落空
        return self::boundedCurlOptions([CURLOPT_RESOLVE => ["{$host}:{$port}:{$addresses[0]}"]]);
    }

    /**
     * 本地 DCV 请求的 Guzzle 选项：禁止重定向，并保证走 curl。
     *
     * 不能用 `stream => true`：Guzzle 会把流式请求交给 PHP 流处理器，CURLOPT_RESOLVE 等 curl 选项被
     * 静默忽略，地址固定形同虚设。响应大小改由 curl 进度回调控制，下载超过上限立即中断，
     * 与原来“最多读 8KB”的限制一致。
     *
     * @param  array<int, mixed>  $curl
     * @return array<string, mixed>
     */
    private static function boundedCurlOptions(array $curl): array
    {
        $curl[CURLOPT_NOPROGRESS] = false;
        $curl[CURLOPT_XFERINFOFUNCTION] = static fn ($handle, int $downloadTotal, int $downloaded): int => $downloaded > self::LOCAL_VALIDATION_BODY_LIMIT ? 1 : 0;

        return ['allow_redirects' => false, 'curl' => $curl];
    }

    private static function normalizeValidationFileContent(string $content): string
    {
        return rtrim(str_replace(["\r\n", "\r"], "\n", $content), "\n");
    }

    /**
     * 验证 CNAME 委托记录（bool 薄包装，行为与历史逐字保持）。
     *
     * 宽松策略：所有 dnsTools 节点 + 本地检测全部尝试，任一匹配即判定有效。
     * 目的是为自动续签放宽验证条件，尽可能发起续签，避免因 DNS 传播延迟
     * 或单节点缓存过期导致误判失败。
     *
     * @param  string  $host  主机名（如 _dnsauth.example.com）
     * @param  string  $expectedTarget  期望的CNAME目标
     * @return bool 是否验证通过
     */
    public static function verifyCnameDelegation(string $host, string $expectedTarget): bool
    {
        return self::verifyCnameDelegationDetailed($host, $expectedTarget)['matched'];
    }

    /**
     * 验证 CNAME 委托记录（三态可达性变体，供委托健康巡检分档）。
     *
     * 在既有「宽松匹配」策略之上，额外向调用方暴露 `authoritative`（本轮是否拿到过任一权威 DNS
     * 答案），据此区分「确认无效（拿到权威答案但无记录/不匹配）」与「不可达（全渠道失败/解析器
     * 不可达）」——巡检对不可达冻结计数、并计入熔断分母，防 dnsTools 停摆误报/误删。
     *
     * authoritative 定义：任一 dnsTools 节点返回 `code=1`（records 为空亦算权威「无记录」），或本地
     * `DnsResolver::cnameRecords` 返回数组（含空数组）；全渠道 HTTP/解析失败且本地返回 null（不可达）
     * → authoritative=false。**本地渠道钉死三态 `cnameRecords`（禁复用把「不可达」并进「无记录」的
     * 塌缩封装 `checkCnameRecordLocal` / `DnsResolver::cname`，误接即 authoritative 恒真 → 熔断/冻结
     * 整体虚设）**。matched 与历史 `verifyCnameDelegation` 逐字等价（含 dnsTools 命中即返回、不查本地）。
     *
     * @param  string  $host  主机名（如 _dnsauth.example.com）
     * @param  string  $expectedTarget  期望的 CNAME 目标
     * @return array{matched: bool, authoritative: bool}
     */
    public static function verifyCnameDelegationDetailed(string $host, string $expectedTarget): array
    {
        $observations = [];
        $expectedNormalized = strtolower(rtrim($expectedTarget, '.'));

        $urls = self::getDnsToolsUrls();
        $client = ! empty($urls)
            ? new Client(['timeout' => 3.0, 'verify' => false]) // 3 秒超时 + 关闭 SSL 校验（对齐历史）
            : null;

        foreach ($urls as $url) {
            $observation = self::probeCnameChain(
                fn (string $queryHost): ?array => self::probeCnameViaDnsTools($client, $url, $queryHost),
                $host,
                $expectedNormalized,
            );
            if ($observation === null) {
                continue; // 该节点未给出权威答案（HTTP/解析失败或 code≠1）
            }

            $observations[] = $observation;

            // 尽早返回：某节点已给出匹配的权威答案 → 不再打后续节点/本地（保留历史「命中即返回」优化）
            if (self::decideCnameOutcome([$observation], $expectedTarget)['matched']) {
                return ['matched' => true, 'authoritative' => true];
            }
        }

        // 未匹配 → 本地三态兜底（钉死 cnameRecords：null=不可达 / []=权威无记录 / 非空=记录列表）
        $localObservation = self::probeCnameChain(function (string $queryHost): ?array {
            $localRecords = app(DnsResolver::class)->cnameRecords($queryHost);

            return $localRecords === null ? null : ['authoritative' => true, 'targets' => $localRecords];
        }, $host, $expectedNormalized);
        $observations[] = $localObservation ?? ['authoritative' => false, 'targets' => []];

        return self::decideCnameOutcome($observations, $expectedTarget);
    }

    /**
     * 在单渠道内追踪最多 8 跳 CNAME 链并防止循环；单跳已直接匹配或为空时不产生额外查询。
     *
     * @param  callable(string): ?array{authoritative: bool, targets: array<int, string>}  $probe
     * @return array{authoritative: bool, targets: array<int, string>}|null
     */
    private static function probeCnameChain(callable $probe, string $host, string $expectedNormalized): ?array
    {
        $visited = [strtolower(rtrim($host, '.')) => true];
        $current = $host;
        $allTargets = [];

        for ($hop = 0; $hop < 8; $hop++) {
            $step = $probe($current);
            if ($step === null) {
                return null;
            }
            if ($step['targets'] === []) {
                break;
            }

            $nextCandidate = null;
            foreach ($step['targets'] as $target) {
                $allTargets[] = $target;
                $normalized = strtolower(rtrim((string) $target, '.'));
                if ($normalized === $expectedNormalized) {
                    return ['authoritative' => true, 'targets' => $allTargets];
                }
                if ($nextCandidate === null && $normalized !== '' && ! isset($visited[$normalized])) {
                    $nextCandidate = $normalized;
                }
            }

            if ($nextCandidate === null) {
                break;
            }
            $visited[$nextCandidate] = true;
            $current = $nextCandidate;
        }

        return ['authoritative' => true, 'targets' => $allTargets];
    }

    /**
     * 单个 dnsTools 节点探测 CNAME：返回该渠道观测 {authoritative, targets}。
     * 节点 HTTP 失败 / 无效 JSON / code≠1 均返回 null（未提供权威答案、不计入 authoritative）。
     *
     * @return array{authoritative: bool, targets: array<int, string>}|null
     */
    private static function probeCnameViaDnsTools(?Client $client, string $url, string $host): ?array
    {
        if ($client === null) {
            return null;
        }

        try {
            $response = $client->post($url.'/api/dns/query', [
                'json' => ['domain' => $host, 'type' => 'CNAME'],
            ]);

            $result = json_decode($response->getBody()->getContents(), true);

            if ($result === null) {
                Log::error('DNS Tools API 返回无效 JSON', ['url' => $url]);

                return null;
            }

            if (($result['code'] ?? 0) !== 1) {
                return null; // 节点未给出权威答案
            }

            // code=1：权威答案（records 为空亦算权威「无记录」）
            $targets = [];
            foreach ($result['data']['records'] ?? [] as $record) {
                if (($record['type'] ?? '') === 'CNAME' && isset($record['value'])) {
                    $targets[] = (string) $record['value'];
                }
            }

            return ['authoritative' => true, 'targets' => $targets];
        } catch (GuzzleException $e) {
            Log::error('DNS Tools CNAME验证API 请求失败', [
                'url' => $url,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * 纯决策：由各渠道观测（authoritative + 该渠道 CNAME 目标列表）产出 {matched, authoritative}。
     *
     * - matched = 任一渠道目标（规范化去尾点、小写）命中 expectedTarget；
     * - authoritative = 任一渠道给出权威答案。
     *
     * 二者均为 OR 归约；matched ⟹ authoritative（仅权威渠道有 targets）。无副作用、可直测四形态
     * （权威匹配 / 权威不匹配 / 权威空记录 / 全渠道失败）。
     *
     * @param  array<int, array{authoritative: bool, targets: array<int, string>}>  $observations
     * @return array{matched: bool, authoritative: bool}
     */
    private static function decideCnameOutcome(array $observations, string $expectedTarget): array
    {
        $expectedTarget = strtolower(rtrim($expectedTarget, '.'));
        $matched = false;
        $authoritative = false;

        foreach ($observations as $observation) {
            if ($observation['authoritative']) {
                $authoritative = true;
            }
            foreach ($observation['targets'] as $target) {
                if (strtolower(rtrim((string) $target, '.')) === $expectedTarget) {
                    $matched = true;
                }
            }
        }

        return ['matched' => $matched, 'authoritative' => $authoritative];
    }

    /**
     * 查询 TXT 记录，支持故障转移
     *
     * @param  string  $host  主机名（如 _certum.example.com）
     * @param  bool  $direct  仅返回直接属于该主机名的 TXT 记录，排除通过 CNAME 链解析到的记录
     * @return array TXT 记录数组
     */
    public static function queryTxtRecords(string $host, bool $direct = false): array
    {
        $urls = self::getDnsToolsUrls();
        $normalizedHost = strtolower(rtrim($host, '.'));

        if (! empty($urls)) {
            $client = new Client([
                'timeout' => 3.0,
                'verify' => false,
            ]);

            foreach ($urls as $url) {
                try {
                    $response = $client->post($url.'/api/dns/query', [
                        'json' => [
                            'domain' => $host,
                            'type' => 'TXT',
                        ],
                    ]);

                    $result = json_decode($response->getBody()->getContents(), true);

                    if ($result === null || ($result['code'] ?? 0) !== 1) {
                        continue;
                    }

                    $records = $result['data']['records'] ?? [];
                    $txtValues = [];
                    foreach ($records as $record) {
                        if (($record['type'] ?? '') !== 'TXT' || ! isset($record['value'])) {
                            continue;
                        }

                        // direct 模式：通过 name 字段精确匹配，排除 CNAME 链解析到的 TXT 记录
                        if ($direct && isset($record['name'])) {
                            $recordName = strtolower(rtrim($record['name'], '.'));
                            if ($recordName !== $normalizedHost) {
                                continue;
                            }
                        }

                        $txtValues[] = $record['value'];
                    }

                    return $txtValues;
                } catch (GuzzleException) {
                    continue;
                }
            }
        }

        // 回退到本地解析：收编到 DnsResolver，与 verifyValidationLocal 共用同一份可注入本地解析，
        // 单测经 app()->instance(DnsResolver::class, $stub) 注桩、不打本机真实 DNS（反模式 15）。
        // direct 模式：先查 CNAME，存在则说明 TXT 来自 CNAME 目标（本地解析无法区分 owner name）。
        $resolver = app(DnsResolver::class);

        if ($direct && ! empty($resolver->cname($host))) {
            return [];
        }

        return $resolver->txt($host);
    }
}
