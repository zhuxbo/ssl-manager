<?php

declare(strict_types=1);

namespace App\Services\Delegation;

use App\Models\CnameDelegation;
use App\Models\Order;
use App\Services\Order\Utils\DnsHost;
use App\Services\Order\Utils\DomainUtil;
use App\Services\Order\Utils\VerifyUtil;
use App\Traits\ApiResponse;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * CNAME 委托管理服务
 * 负责委托记录的创建、查询、健康检查等核心业务逻辑
 */
class CnameDelegationService
{
    use ApiResponse;

    private DelegationConfigService $configService;

    public function __construct(?DelegationConfigService $configService = null)
    {
        $this->configService = $configService ?? app(DelegationConfigService::class);
    }

    /**
     * 创建或获取委托记录
     *
     * @param  int  $userId  用户ID
     * @param  string  $zone  委托域（可能是根域或子域）
     * @param  string  $prefix  委托前缀
     * @param  bool  $inheritRootProxyDomain  自动续签/Deploy 发起新建子域委托时沿用根域原代理域，手工发起使用当前默认新代理域
     */
    public function createOrGet(
        int $userId,
        string $zone,
        string $prefix,
        bool $inheritRootProxyDomain = false,
    ): CnameDelegation {
        $zone = self::resolveZone($zone, '');
        $key = ['user_id' => $userId, 'zone' => $zone, 'prefix' => $prefix];

        return CnameDelegation::firstOrCreate($key, function () use ($userId, $zone, $prefix, $inheritRootProxyDomain): array {
            $rootDelegation = $this->findRootDelegation($userId, $zone, $prefix);

            return [
                'label' => $rootDelegation
                    ? $rootDelegation->label
                    : $this->generateLabel($userId, "$prefix.".(DomainUtil::getRootDomain($zone) ?: $zone)),
                'proxy_domain' => $inheritRootProxyDomain
                    ? $this->resolveInitialProxyDomain($rootDelegation)
                    : $this->defaultProxyDomain(),
                'valid' => false,
                'fail_count' => 0,
                'last_error' => '',
            ];
        });
    }

    public function defaultProxyDomain(): string
    {
        $proxyDomain = $this->configService->defaultDomain();
        if ($proxyDomain === '' || $this->configService->get($proxyDomain) === []) {
            throw new RuntimeException('默认委托代理域未配置或配置无效');
        }

        return $proxyDomain;
    }

    public function targetForProxyDomain(CnameDelegation $delegation, string $proxyDomain): string
    {
        return $delegation->label.'.'.$this->configService->normalizeDomain($proxyDomain);
    }

    public function proxyDomainFromTarget(CnameDelegation $delegation, string $target): ?string
    {
        try {
            $target = $this->configService->normalizeDomain($target);
        } catch (\InvalidArgumentException) {
            return null;
        }

        $prefix = strtolower($delegation->label).'.';
        if (! str_starts_with($target, $prefix)) {
            return null;
        }

        $proxyDomain = substr($target, strlen($prefix));

        return $proxyDomain !== '' && $this->configService->get($proxyDomain) !== []
            ? $proxyDomain
            : null;
    }

    private function findRootDelegation(int $userId, string $zone, string $prefix): ?CnameDelegation
    {
        $root = DomainUtil::getRootDomain($zone) ?: $zone;
        if ($root === $zone) {
            return null;
        }

        return $this->findExact($userId, $root, $prefix);
    }

    private function resolveInitialProxyDomain(?CnameDelegation $rootDelegation): string
    {
        // 子域新建委托时优先沿用根域仍在用的有效代理域，避免切换默认域后同订单拆出两个代理域目标。
        $rootProxyDomain = $rootDelegation?->proxy_domain;
        if (is_string($rootProxyDomain) && $rootProxyDomain !== '') {
            try {
                if ($this->configService->get($rootProxyDomain) !== []) {
                    return $this->configService->normalizeDomain($rootProxyDomain);
                }
            } catch (\InvalidArgumentException) {
                // 根域残留畸形代理域时安全回落当前默认域
            }
        }

        return $this->defaultProxyDomain();
    }

    private function rootLabel(int $userId, string $zone, string $prefix): string
    {
        $root = DomainUtil::getRootDomain($zone) ?: $zone;
        // 根域可能已有旧版 64 位 label，子域继续使用客户已配置的目标。
        $existing = $this->findRootDelegation($userId, $zone, $prefix);
        if ($existing) {
            return $existing->label;
        }

        return $this->generateLabel($userId, "$prefix.$root");
    }

    /**
     * 生成哈希标签（SHA256 前32 字符）
     * 使用用户ID+域名组合确保每个用户的委托label唯一
     *
     * @param  int  $userId  用户ID
     * @param  string  $delegatedFqdn  委托FQDN（如 _dnsauth.example.com）
     * @return string 32 字符的哈希标签
     */
    protected function generateLabel(int $userId, string $delegatedFqdn): string
    {
        // 规范化：转小写ASCII
        $normalized = strtolower(DomainUtil::convertToAscii($delegatedFqdn));

        // 使用 用户ID + 域名 的组合字符串生成hash，确保不同用户的相同域名有不同label
        $uniqueString = $userId.':'.$normalized;

        // 使用 SHA256 的前 32 字符，既保证唯一性又不会太长
        return substr(hash('sha256', $uniqueString), 0, 32);
    }

    /** 精确查找当前产品要求的委托主机。 */
    public function findDelegation(int $userId, string $domain, string $ca, bool $singleDomain = false): ?CnameDelegation
    {
        return $this->findExact($userId, self::resolveZone($domain, $ca, $singleDomain), self::getDelegationPrefixForCa($ca));
    }

    public function findValidDelegation(int $userId, string $domain, string $ca, bool $singleDomain = false): ?CnameDelegation
    {
        return $this->findExact($userId, self::resolveZone($domain, $ca, $singleDomain), self::getDelegationPrefixForCa($ca), true);
    }

    public function findBound(int $userId, array $item, string $ca, bool $singleDomain): ?CnameDelegation
    {
        if (empty($item['domain']) || empty($item['delegation_id'])) {
            return null;
        }

        return CnameDelegation::where('user_id', $userId)
            ->where('zone', self::resolveZone($item['domain'], $ca, $singleDomain))
            ->where('prefix', self::getDelegationPrefixForCa($ca))
            ->find($item['delegation_id']);
    }

    public static function validationForCheck(Order $order): array
    {
        $cert = $order->latestCert;
        $validation = $cert->validation ?? [];
        if (empty($cert->dcv['is_delegate'])) {
            return $validation;
        }

        return self::filterValidationForOrder(
            $validation, $cert->alternative_names ?? '', $cert->dcv['ca'] ?? $order->product->ca ?? '',
            (int) $order->product->total_max === 1,
        );
    }

    public static function filterValidationForOrder(array $validation, string $domains, string $ca, bool $singleDomain): array
    {
        $allowed = self::allowedValidationDomains($domains, $ca, $singleDomain);
        if ($allowed === []) {
            return $validation;
        }

        return array_filter($validation, function (array $item) use ($allowed, $ca, $singleDomain): bool {
            $domain = DnsHost::normalize($item['domain'] ?? '');
            if (in_array($domain, $allowed, true)) {
                return true;
            }

            // 保留上游的额外记录以供查询，校验只处理当前订单的绑定。
            if (($item['is_delegate'] ?? null) === false) {
                return false;
            }

            // 旧版可能为只含根域的 Certum 单域订单补出一条 www 委托。
            $root = DnsHost::validationZone($domain, $ca, $singleDomain, 'txt');

            return ! ($singleDomain && strtolower($ca) === 'certum'
                && $domain === 'www.'.$root && in_array($root, $allowed, true));
        });
    }

    private static function allowedValidationDomains(string $domains, string $ca, bool $singleDomain): array
    {
        $sans = array_filter(array_map('trim', explode(',', $domains)), fn (string $name): bool => $name !== '');

        return array_map([DnsHost::class, 'normalize'], $singleDomain
            ? [...$sans, ...self::requiredZones($domains, $ca, true)]
            : $sans);
    }

    /**
     * 绑定当前订单要求的每个 CNAME；上游可能只返回赠送域对中的一条。
     * 缺失条目使用自己的冻结目标。Certum 单域名根域和 www 可共用上游根域挑战。
     */
    public function completeValidation(
        int $userId,
        string $domains,
        array $validation,
        array $dcv,
        bool $singleDomain,
        bool $useDefaultTarget = false,
        array $previous = [],
        bool $inheritRootProxyDomain = false,
    ): array {
        $ca = $dcv['ca'] ?? '';
        $prefix = self::getDelegationPrefixForCa($ca);
        $zones = self::requiredZones($domains, $ca, $singleDomain);
        // 多域名的通配符和裸域可共用同一 CNAME，但上游可能分别颁发 TXT 值。
        $validationKey = fn (string $domain): string => $singleDomain
            ? self::resolveZone($domain, $ca, true)
            : DnsHost::normalize($domain);
        $sans = array_filter(array_map('trim', explode(',', $domains)), fn (string $name): bool => $name !== '');
        $required = $singleDomain ? $zones : $sans;
        $allowed = self::allowedValidationDomains($domains, $ca, $singleDomain);
        $previousByDomain = [];
        foreach ($previous as $old) {
            $oldDomain = DnsHost::normalize($old['domain'] ?? '');
            if ($oldDomain !== '') {
                $previousByDomain[$oldDomain] = $old;
            }
        }
        $present = [];
        $rootTokens = [];
        $freshRootTokens = [];
        foreach ($validation as $row) {
            if (! in_array(DnsHost::normalize($row['domain'] ?? ''), $allowed, true)) {
                continue;
            }
            $domain = $row['domain'];
            $normDomain = DnsHost::normalize($domain);
            $present[] = $validationKey($domain);
            if ($singleDomain && strtolower($ca) === 'certum' && strtolower($row['method'] ?? 'txt') === 'txt'
                && ($row['is_delegate'] ?? true) !== false && ($row['value'] ?? '') !== '') {
                $root = DomainUtil::getRootDomain($normDomain);
                if (in_array('www.'.$root, $zones, true)
                    && in_array($normDomain, [DnsHost::normalize($root), DnsHost::normalize('www.'.$root)], true)
                    && DnsHost::owner($row['host'] ?? '', $domain) === DnsHost::normalize("$prefix.$root")) {
                    $rootTokens[$root][$row['value']] = $row['value'];
                    if ($row['value'] !== ($previousByDomain[$normDomain]['value'] ?? null)) {
                        $freshRootTokens[$root][$row['value']] = $row['value'];
                    }
                }
            }
        }
        $sharedValues = [];
        foreach ($rootTokens as $root => $tokens) {
            if (count($tokens) === 1) {
                $sharedValues[$root] = $sharedValues['www.'.$root] = reset($tokens);
            } elseif (count($freshRootTokens[$root] ?? []) === 1) {
                $sharedValues[$root] = $sharedValues['www.'.$root] = reset($freshRootTokens[$root]);
            }
        }
        foreach ($required as $domain) {
            $key = $validationKey($domain);
            if (in_array($key, $present, true)) {
                continue;
            }
            $present[] = $key;
            $zone = self::resolveZone($domain, $ca, $singleDomain);
            $item = ['domain' => $domain, 'method' => 'txt'];
            $templateHost = $dcv['dns']['host'] ?? '';
            if (isset($sharedValues[$zone])) {
                $item['value'] = $sharedValues[$zone];
            } elseif (isset($dcv['dns']['value']) && ($templateHost === '' || DnsHost::fromTemplate($templateHost, $zone) === DnsHost::normalize("$prefix.$zone"))) {
                $item['value'] = $dcv['dns']['value'];
            }
            foreach ($previous as $old) {
                if ($validationKey($old['domain'] ?? '') === $key) {
                    $keys = ['delegation_id', 'delegation_target', 'is_delegate'];
                    if (isset($item['value']) && $item['value'] === ($old['value'] ?? null)) {
                        array_push($keys, 'auto_txt_written', 'auto_txt_written_at');
                    }
                    $item += array_intersect_key($old, array_flip($keys));
                    break;
                }
            }
            $validation[] = $item;
        }

        // 收集同订单在相同根域下已冻结的有效代理域，供 commit/sync 补齐赠送域时保持同单目标一致。
        $orderProxyByRoot = [];
        if (! $useDefaultTarget) {
            foreach ([...$previous, ...$validation] as $row) {
                $rowDomain = $row['domain'] ?? '';
                $rowTarget = $row['delegation_target'] ?? '';
                if (! is_string($rowDomain) || $rowDomain === '' || ! is_string($rowTarget) || $rowTarget === '') {
                    continue;
                }
                $rowRoot = DomainUtil::getRootDomain(DnsHost::normalize(preg_replace('/^\*\./', '', $rowDomain))) ?: '';
                if ($rowRoot === '' || isset($orderProxyByRoot[$rowRoot])) {
                    continue;
                }
                $dotPos = strpos($rowTarget, '.');
                if ($dotPos === false) {
                    continue;
                }
                $candidateProxy = substr($rowTarget, $dotPos + 1);
                try {
                    if ($candidateProxy !== '' && $this->configService->get($candidateProxy) !== []) {
                        $orderProxyByRoot[$rowRoot] = $this->configService->normalizeDomain($candidateProxy);
                    }
                } catch (\InvalidArgumentException) {
                    // 忽略异常历史快照
                }
            }
        }

        foreach ($validation as &$item) {
            $domain = $item['domain'] ?? '';
            $zone = self::resolveZone($domain, $ca, $singleDomain);
            if (! in_array(DnsHost::normalize($domain), $allowed, true)) {
                $item['is_delegate'] = false;
                unset($item['delegation_id'], $item['delegation_zone'], $item['delegation_target'], $item['delegation_valid'], $item['auto_txt_written'], $item['auto_txt_written_at']);
            }
            if (($item['is_delegate'] ?? null) === false || strtolower($item['method'] ?? 'txt') !== 'txt') {
                continue;
            }

            if (isset($sharedValues[$zone])) {
                $normDomain = DnsHost::normalize($domain);
                $prevValue = $previousByDomain[$normDomain]['value'] ?? null;
                $zoneRoot = DomainUtil::getRootDomain($normDomain) ?: $zone;
                $prevRootValue = $previousByDomain[DnsHost::normalize($zoneRoot)]['value'] ?? null;
                if (($item['value'] ?? '') === '') {
                    $item['value'] = $sharedValues[$zone];
                } elseif ($prevValue !== null
                    && ($item['value'] ?? null) === $prevValue
                    && $item['value'] !== $sharedValues[$zone]
                    && ($prevRootValue === $prevValue || DnsHost::owner($item['host'] ?? '', $domain) === DnsHost::normalize("$prefix.$zoneRoot"))) {
                    // Certum 单域名共享根域 TXT 轮换时，同步更新仍停留在旧共享值的兄弟条目并清除写入标记。
                    $item['value'] = $sharedValues[$zone];
                    unset($item['auto_txt_written'], $item['auto_txt_written_at']);
                }
            }

            $delegation = $this->createOrGet(
                $userId,
                $zone,
                $prefix,
                inheritRootProxyDomain: ! $useDefaultTarget && $inheritRootProxyDomain,
            );
            $sameBinding = (int) ($item['delegation_id'] ?? 0) === $delegation->id;
            $target = $item['delegation_target'] ?? '';
            $zoneRoot = DomainUtil::getRootDomain(DnsHost::normalize($zone)) ?: '';
            // 相同 label 的历史目标仍可冻结在原代理域；有效状态始终只认精确委托行。
            if ($useDefaultTarget) {
                $target = $this->targetForProxyDomain($delegation, $this->defaultProxyDomain());
            } elseif ($target === '' && isset($orderProxyByRoot[$zoneRoot])) {
                $target = $this->targetForProxyDomain($delegation, $orderProxyByRoot[$zoneRoot]);
            } elseif ($target === '' || (! $sameBinding && $this->proxyDomainFromTarget($delegation, $target) === null)) {
                $target = $delegation->target_fqdn;
            }
            if (! $sameBinding) {
                unset($item['auto_txt_written'], $item['auto_txt_written_at'], $item['verified'], $item['error']);
            }

            $item['is_delegate'] = true;
            $item['delegation_id'] = $delegation->id;
            $item['delegation_zone'] = $zone;
            $item['delegation_target'] = $target;
            $item['delegation_valid'] = $delegation->valid && $target === $delegation->target_fqdn;
            $item['host'] = DnsHost::relative(DnsHost::normalize("$prefix.$zone"), $domain);
        }
        unset($item);

        return $validation;
    }

    public function findExact(int $userId, string $zone, string $prefix, bool $onlyValid = false): ?CnameDelegation
    {
        $where = [
            'user_id' => $userId,
            'zone' => $zone,
            'prefix' => $prefix,
        ];

        if ($onlyValid) {
            $where['valid'] = true;
        }

        return CnameDelegation::where($where)->first();
    }

    /** 无效委托的固定失败原因（用户友好、不含原始异常/SQL 回显）。 */
    public const INVALID_LAST_ERROR = 'CNAME记录不匹配或未配置';

    /** fail_count 硬截断上限，避免 TINYINT UNSIGNED 溢出。 */
    public const FAIL_COUNT_MAX = 100;

    /**
     * 纯探测委托有效性（三态，不写库）。
     *
     * 经 VerifyUtil 三态可达性变体区分：
     * - `valid`：拿到权威答案且 CNAME 命中期望目标；
     * - `invalid`：拿到权威答案但无记录/不匹配（确认无效）；
     * - `unreachable`：全渠道失败/解析器不可达（无任何权威答案），或探测本身抛异常。
     *
     * 探测异常一律归 `unreachable`，不当作 invalid 累加 fail_count。
     *
     * @return string valid|invalid|unreachable
     */
    private function probeProxyDomain(CnameDelegation $delegation, string $proxyDomain): string
    {
        // DNS 查询需要 Punycode 格式
        $host = DomainUtil::convertToAscii("$delegation->prefix.$delegation->zone");
        $expectedTarget = $this->targetForProxyDomain($delegation, $proxyDomain);

        try {
            $result = VerifyUtil::verifyCnameDelegationDetailed($host, $expectedTarget);

            if (! $result['authoritative']) {
                return 'unreachable';
            }

            return $result['matched'] ? 'valid' : 'invalid';
        } catch (Throwable $e) {
            // 探测层异常按不可达处理（冻结计数）；原始异常仅进日志，绝不落 last_error/入用户邮件
            Log::warning('CNAME委托探测异常（按不可达处理，冻结计数）', [
                'id' => $delegation->id,
                'host' => $host,
                'error' => $e->getMessage(),
            ]);

            return 'unreachable';
        }
    }

    /**
     * 按“完整默认域优先，其余完整配置随后”的顺序检测实际 CNAME 目标。
     *
     * @return array{outcome: string, proxy_domain: string|null}
     */
    public function probeConfiguredDomains(CnameDelegation $delegation): array
    {
        $configs = $this->configService->all();
        $defaultDomain = $this->configService->defaultDomain();
        $domains = [];

        if ($defaultDomain !== '' && isset($configs[$defaultDomain])) {
            $domains[] = $defaultDomain;
        }
        foreach (array_keys($configs) as $domain) {
            if ($domain !== $defaultDomain) {
                $domains[] = $domain;
            }
        }

        $authoritative = false;
        foreach ($domains as $domain) {
            $outcome = $this->probeProxyDomain($delegation, $domain);
            if ($outcome !== 'valid') {
                $authoritative = $authoritative || $outcome === 'invalid';

                continue;
            }

            return ['outcome' => 'valid', 'proxy_domain' => $domain];
        }

        return [
            'outcome' => $authoritative ? 'invalid' : 'unreachable',
            'proxy_domain' => null,
        ];
    }

    public function probeValidity(CnameDelegation $delegation): string
    {
        return $this->probeConfiguredDomains($delegation)['outcome'];
    }

    /**
     * 按三态探测结论落库。
     *
     * - `valid`：valid=true + 归零 fail_count + 清 last_error；
     * - `invalid`：valid=false + fail_count 递增（硬截断 100 防 TINYINT 溢出）+ 固定 last_error；
     * - `unreachable`：**冻结计数**——不写 valid/fail_count/last_error，仅更新 last_checked_at 留痕。
     *
     * @param  string  $outcome  probeValidity 的返回值
     * @return bool 是否有效（valid=true 时返回 true，其余 false，与历史 fail-safe 一致）
     */
    public function applyProbeOutcome(
        CnameDelegation $delegation,
        string $outcome,
        ?string $proxyDomain = null,
    ): bool {
        $delegation->last_checked_at = now();

        switch ($outcome) {
            case 'valid':
                if ($proxyDomain !== null) {
                    $delegation->proxy_domain = $proxyDomain;
                }
                $delegation->valid = true;
                $delegation->fail_count = 0;
                $delegation->last_error = '';
                $delegation->save();

                return true;

            case 'invalid':
                $delegation->valid = false;
                // 硬截断（见 FAIL_COUNT_MAX）：超过没有累加意义，且避免 TINYINT UNSIGNED 溢出
                $delegation->fail_count = min($delegation->fail_count + 1, self::FAIL_COUNT_MAX);
                $delegation->last_error = self::INVALID_LAST_ERROR;
                Log::warning('CNAME委托健康检查失败', [
                    'id' => $delegation->id,
                    'zone' => $delegation->zone,
                    'fail_count' => $delegation->fail_count,
                ]);
                $delegation->save();

                return false;

            case 'unreachable':
            default:
                // 冻结计数：不污染 valid/fail_count/last_error（dnsTools 停摆轮结果不可信），仅留痕
                $delegation->save();
                Log::warning('CNAME委托探测不可达（冻结计数，不计失败）', [
                    'id' => $delegation->id,
                    'zone' => $delegation->zone,
                    'fail_count' => $delegation->fail_count,
                ]);

                return false;
        }
    }

    /**
     * 周巡检按探测前的 last_checked_at 做单字段 CAS；期间已有更新或记录已删时丢弃陈旧结果。
     *
     * @return bool 是否实际落库
     */
    public function applyProbeOutcomeIfUnchanged(
        int $delegationId,
        string $outcome,
        ?CarbonInterface $expectedLastCheckedAt,
        ?string $proxyDomain = null,
    ): bool {
        $attributes = match ($outcome) {
            'valid' => array_filter([
                'proxy_domain' => $proxyDomain,
                'valid' => true,
                'fail_count' => 0,
                'last_error' => '',
            ], fn (mixed $value) => $value !== null),
            'invalid' => [
                'valid' => false,
                // 硬截断（见 FAIL_COUNT_MAX）：与 applyProbeOutcome 同语义，DB 侧原子自增免 lost update
                'fail_count' => DB::raw('LEAST(fail_count + 1, '.self::FAIL_COUNT_MAX.')'),
                'last_error' => self::INVALID_LAST_ERROR,
            ],
            // unreachable：冻结计数（不写 valid/fail_count/last_error），仅 last_checked_at 留痕
            default => [],
        };

        $affected = CnameDelegation::whereKey($delegationId)
            ->whereRaw('last_checked_at <=> ?', [$expectedLastCheckedAt?->format('Y-m-d H:i:s')])
            ->update($attributes + ['last_checked_at' => now()]);

        if ($affected === 0) {
            Log::info('CNAME委托巡检落库跳过（探测期间已有更新鲜结论落库或记录已删除）', [
                'id' => $delegationId,
                'outcome' => $outcome,
            ]);

            return false;
        }

        if ($outcome === 'invalid') {
            Log::warning('CNAME委托健康检查失败', ['id' => $delegationId]);
        } elseif ($outcome === 'unreachable') {
            Log::warning('CNAME委托探测不可达（冻结计数，不计失败）', ['id' => $delegationId]);
        }

        return true;
    }

    /**
     * 检查并更新委托有效性（探测 + 落库组合，签名与历史保持）。
     *
     * 探测不可达时返回 false，保留上次状态和失败计数。
     *
     * @return bool 是否有效
     */
    public function checkAndUpdateValidity(CnameDelegation $delegation): bool
    {
        $result = $this->probeConfiguredDomains($delegation);

        return $this->applyProbeOutcome(
            $delegation,
            $result['outcome'],
            $result['proxy_domain'],
        );
    }

    /**
     * 附加 CNAME 配置指引
     *
     * @param  CnameDelegation  $delegation  委托记录
     */
    public function withCnameGuide(CnameDelegation $delegation): array
    {
        $data = $delegation->toArray();

        // 添加 CNAME 配置指引
        $data['cname_to'] = [
            'host' => "$delegation->prefix.$delegation->zone",
            'value' => $delegation->target_fqdn,
        ];

        return $data;
    }

    /**
     * 检测 TXT 记录冲突
     * CNAME 不能与其他记录类型共存，如果同名下有 TXT 记录则委托不生效
     */
    public function checkTxtConflict(CnameDelegation $delegation): ?string
    {
        $host = DomainUtil::convertToAscii("$delegation->prefix.$delegation->zone");

        try {
            $txtRecords = VerifyUtil::queryTxtRecords($host, direct: true);

            if (! empty($txtRecords)) {
                return "检测到 $host 存在TXT记录，TXT和CNAME同一名称同时存在会导致CNAME委托不生效，请删除TXT记录";
            }
        } catch (Throwable $e) {
            Log::warning('TXT冲突检测异常', [
                'host' => $host,
                'error' => $e->getMessage(),
            ]);
        }

        return null;
    }

    /**
     * 委托前缀白名单（从 config 派生：ca_map 全部 prefix + default prefix，去重）
     *
     * 单一来源供所有"前缀有效性校验"复用（请求验证、host 解析白名单等），
     * 避免硬编码 `['_certum', '_pki-validation', '_dnsauth']` 在多处漂移。
     *
     * @return string[]
     */
    public static function supportedPrefixes(): array
    {
        return array_values(array_unique([
            ...array_column(config('delegation.ca_map'), 'prefix'),
            config('delegation.default.prefix'),
        ]));
    }

    /**
     * 根据 CA 获取委托验证前缀（config 驱动，未知 CA 回落 default）
     *
     * 注意：用 config() 的 dot 访问而非数组下标，避免未知 ca 触发 undefined-key warning。
     * `false ?? x` 不回落、`null ?? x` 才回落——未知 ca（config 返回 null）才落 default。
     */
    public static function getDelegationPrefixForCa(string $ca): string
    {
        return config('delegation.ca_map.'.strtolower($ca).'.prefix')
            ?? config('delegation.default.prefix');
    }

    /**
     * 计算委托绑定域：
     * 现行策略下，非 Certum 单域名产品的直属 www 回落到注册根域，而 Certum 单域名委托 www 不回落根域；
     * 其余普通子域、通配符（去 *.）及所有多域名产品均按实际域名精确绑定。
     */
    public static function resolveZone(string $domain, string $ca, bool $singleDomain = false): string
    {
        return DomainUtil::convertToUnicode(DnsHost::validationZone($domain, $ca, $singleDomain, 'delegation'));
    }

    /**
     * 一张证书需要独立检测的委托域：
     * Certum 单域名委托在包含直属 www 时不回落根域，需同时检测 www.<root> 与 <root> 两条 CNAME；其他品牌单域名 www 回落根域。
     *
     * @return list<string>
     */
    public static function requiredZones(string $domains, string $ca, bool $singleDomain): array
    {
        $names = array_filter(array_map('trim', explode(',', $domains)), fn (string $name): bool => $name !== '');
        $zones = [];
        foreach ($names as $name) {
            $zone = self::resolveZone($name, $ca, $singleDomain);
            $zones[] = $zone;
            if ($singleDomain && strtolower($ca) === 'certum' && ! str_starts_with($name, '*.')) {
                $root = DomainUtil::getRootDomain($zone);
                if ($root && $zone === 'www.'.$root) {
                    $zones[] = $root;
                }
            }
        }

        return array_values(array_unique($zones));
    }

    /**
     * 更新委托记录（可选功能：重新生成 label）
     *
     * @param  int  $userId  用户ID
     * @param  int  $id  委托记录ID
     * @param  array  $data  更新数据
     */
    public function update(int $userId, int $id, array $data): CnameDelegation
    {
        $delegation = CnameDelegation::where('user_id', $userId)
            ->where('id', $id)
            ->firstOrFail();

        // 如果需要重新生成 label
        if (isset($data['regen_label']) && $data['regen_label']) {
            $delegation->label = $this->rootLabel($userId, $delegation->zone, $delegation->prefix);
            $delegation->valid = false; // 需要重新验证
            $delegation->fail_count = 0;
            $delegation->last_error = '';
        }

        $delegation->save();

        return $delegation;
    }
}
