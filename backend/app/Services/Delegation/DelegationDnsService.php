<?php

declare(strict_types=1);

namespace App\Services\Delegation;

use App\Services\Delegation\Dns\DelegationDnsProvider;
use App\Services\Delegation\Dns\DelegationDnsProviderFactory;
use App\Services\Delegation\Dns\DnsProviderException;
use App\Services\Notification\SystemAlert;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * 委托验证 DNS 管理服务
 * 负责管理委托验证过程中的 DNS TXT 记录设置和清理
 */
class DelegationDnsService
{
    /** 同一代理域连续写入 TXT 失败达到该次数后发送管理员去重告警（过滤单次网络瞬断）。 */
    private const WRITE_FAILURE_ALERT_THRESHOLD = 2;

    private const WRITE_FAILURE_ALERT_TTL_HOURS = 24;

    private const WRITE_FAILURE_COUNT_PREFIX = 'delegation_dns_write_fail:';

    private const WRITE_FAILURE_DEDUPE_PREFIX = 'delegation_dns_write:';

    private ?string $lastError = null;

    public function lastError(): ?string
    {
        return $this->lastError;
    }

    public function __construct(
        private readonly DelegationDnsProviderFactory $factory = new DelegationDnsProviderFactory,
        private readonly DelegationConfigService $configs = new DelegationConfigService,
    ) {}

    /**
     * 按 label 直接设置 TXT 记录（用于自动委托验证）
     *
     * @param  string  $proxyDomain  代理域名
     * @param  string  $label  哈希标签
     * @param  array  $values  TXT 值数组
     * @return bool 是否成功设置
     */
    public function setTxtByLabel(string $proxyDomain, string $label, array $values): bool
    {
        $this->lastError = null;
        if (empty($proxyDomain) || empty($label) || empty($values)) {
            $this->lastError = '委托域、记录名或 TXT 值为空';

            return false;
        }

        try {
            $written = $this->provider($proxyDomain)->upsertTxt(
                $label,
                array_values(array_unique($values)),
            );

            if ($written) {
                $this->recordWriteSuccess($proxyDomain);

                return true;
            }

            $this->lastError = '委托 TXT 记录写入失败';
            Log::error('委托 TXT 记录写入失败', [
                'proxy_domain' => $proxyDomain,
                'label' => $label,
                'reason' => $this->lastError,
            ]);
            $this->recordWriteFailure($proxyDomain, $this->lastError);

            return false;
        } catch (Throwable $e) {
            $this->lastError = $e instanceof DnsProviderException
                ? $e->getMessage()
                : ($e instanceof InvalidArgumentException ? '委托 DNS 配置无效或不完整' : '委托 DNS 内部处理异常，请检查服务端日志');
            Log::error('委托 TXT 记录写入失败', [
                'proxy_domain' => $proxyDomain,
                'label' => $label,
                'exception' => $e::class,
                'reason' => $this->lastError,
            ]);
            $this->recordWriteFailure($proxyDomain, $this->lastError);

            return false;
        }
    }

    /**
     * 代理域写入成功：清零连续失败计数并复位 SystemAlert 去重键（恢复后再故障可立即告警）。
     */
    private function recordWriteSuccess(string $proxyDomain): void
    {
        try {
            $domain = $this->normalizeAlertDomain($proxyDomain);
            Cache::store('runtime')->forget(self::WRITE_FAILURE_COUNT_PREFIX.$domain);
            app(SystemAlert::class)->clearDedupe(self::WRITE_FAILURE_DEDUPE_PREFIX.$domain);
        } catch (Throwable) {
            // 告警/缓存辅助路径绝不破坏写入契约
        }
    }

    /**
     * 代理域写入失败：累计连续失败次数，达阈值发送按代理域去重（TTL 24h）的管理员告警。
     */
    private function recordWriteFailure(string $proxyDomain, string $safeReason): void
    {
        try {
            $domain = $this->normalizeAlertDomain($proxyDomain);
            $countKey = self::WRITE_FAILURE_COUNT_PREFIX.$domain;
            Cache::store('runtime')->add($countKey, 0, now()->addHours(self::WRITE_FAILURE_ALERT_TTL_HOURS));
            $count = (int) Cache::store('runtime')->increment($countKey);

            if ($count < self::WRITE_FAILURE_ALERT_THRESHOLD) {
                return;
            }

            app(SystemAlert::class)->send(
                'delegation_dns_write',
                "委托代理域 {$domain} TXT 写入失败",
                "委托代理域 {$domain} 连续 {$count} 次写入 TXT 记录失败，请检查 DNS 服务商配置、凭据与接口状态。最近原因：{$safeReason}",
                [
                    'proxy_domain' => $domain,
                    'consecutive_failures' => $count,
                    'reason' => $safeReason,
                ],
                self::WRITE_FAILURE_DEDUPE_PREFIX.$domain,
                self::WRITE_FAILURE_ALERT_TTL_HOURS,
                'write_failed',
            );
        } catch (Throwable) {
            // 告警/缓存辅助路径绝不破坏写入契约
        }
    }

    private function normalizeAlertDomain(string $proxyDomain): string
    {
        try {
            return $this->configs->normalizeDomain($proxyDomain);
        } catch (Throwable) {
            return strtolower(rtrim(trim($proxyDomain), '.'));
        }
    }

    /**
     * 按 label 删除 TXT 记录
     *
     * @param  string  $proxyDomain  代理域名
     * @param  string  $label  哈希标签
     */
    public function deleteTxtByLabel(string $proxyDomain, string $label): void
    {
        if (empty($proxyDomain) || empty($label)) {
            return;
        }

        $this->provider($proxyDomain)->deleteTxt($label);
    }

    /**
     * 按列表快照中的记录 ID 精确删除；删除异常后以重新枚举确认记录已消失，实现并发幂等。
     */
    public function deleteRecords(string $proxyDomain, array $recordIds): void
    {
        $provider = $this->provider($proxyDomain);

        foreach (array_values(array_unique($recordIds, SORT_REGULAR)) as $recordId) {
            try {
                $provider->deleteRecords([$recordId]);
            } catch (Throwable $deleteError) {
                try {
                    $remainingIds = array_map(
                        'strval',
                        array_column($provider->allTxt(), 'id'),
                    );
                } catch (Throwable) {
                    throw $deleteError;
                }

                if (in_array((string) $recordId, $remainingIds, true)) {
                    throw $deleteError;
                }
            }
        }
    }

    public function getAllTxtRecords(string $proxyDomain): array
    {
        return $this->provider($proxyDomain)->allTxt();
    }

    private function provider(string $proxyDomain): DelegationDnsProvider
    {
        return $this->factory->make($this->configs->get($proxyDomain));
    }
}
