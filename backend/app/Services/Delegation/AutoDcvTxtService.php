<?php

declare(strict_types=1);

namespace App\Services\Delegation;

use App\Models\Cert;
use App\Models\CnameDelegation;
use App\Models\Order;
use App\Services\Order\Utils\DnsHost;
use App\Services\Order\Utils\DomainUtil;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 自动 DCV TXT 写入服务
 * 负责根据委托配置自动写入 TXT 记录并触发验证
 */
class AutoDcvTxtService
{
    private ?string $lastError = null;

    public function lastError(): ?string
    {
        return $this->lastError;
    }

    protected CnameDelegationService $delegationService;

    protected DelegationDnsService $dnsService;

    public function __construct()
    {
        $this->delegationService = new CnameDelegationService;
        $this->dnsService = new DelegationDnsService;
    }

    /** 同步离开 processing 后，按原证书目标和 TXT 值清理；失败留给每日任务补漏。 */
    public function cleanupCertificate(Cert $cert): void
    {
        try {
            $validation = $cert->validation ?? [];
            if (! collect($validation)->contains(fn ($item) => ! empty($item['delegation_id']))) {
                return;
            }

            $processing = Cert::where('status', 'processing')->where('validation', 'like', '%delegation_id%')
                ->pluck('validation')->flatten(1);
            $delegations = CnameDelegation::whereIn('id', collect($validation)->merge($processing)
                ->pluck('delegation_id')->filter()->unique())->get()->keyBy('id');
            $targetFor = function (array $item) use ($delegations): ?string {
                $delegation = $delegations->get($item['delegation_id'] ?? null);
                if (! $delegation) {
                    return null;
                }
                $target = $item['delegation_target'] ?? null;
                $domain = $target === null || $target === ''
                    ? $delegation->proxy_domain
                    : $this->delegationService->proxyDomainFromTarget($delegation, $target);

                return $domain ? $delegation->label.'.'.$domain : null;
            };
            $recordsByDomain = [];
            $cleaned = [];
            foreach ($validation as $item) {
                $target = $targetFor($item);
                $value = $item['value'] ?? null;
                if ($target === null || ! is_string($value) || $value === '') {
                    continue;
                }
                if ($processing->contains(fn ($other) => ($other['value'] ?? null) === $value
                    && $targetFor($other) === $target)) {
                    continue;
                }

                [$label, $domain] = explode('.', $target, 2);
                try {
                    $recordsByDomain[$domain] ??= $this->dnsService->getAllTxtRecords($domain);
                    $ids = collect($recordsByDomain[$domain])->filter(fn ($record) => $record['name'] === $label && $record['value'] === $value)->pluck('id')->all();
                    $this->dnsService->deleteRecords($domain, $ids);
                    $cleaned[$target][$value] = true;
                } catch (Throwable $e) {
                    Log::error('同步后委托 TXT 清理失败', [
                        'cert_id' => $cert->id,
                        'proxy_domain' => $domain,
                        'exception' => $e::class,
                    ]);
                }
            }

            $current = Cert::select('id', 'validation')->find($cert->id);
            if ($current && $cleaned !== []) {
                $items = $current->validation ?? [];
                foreach ($items as &$item) {
                    if (isset($cleaned[$targetFor($item) ?? ''][$item['value'] ?? ''])) {
                        unset($item['auto_txt_written'], $item['auto_txt_written_at']);
                    }
                }
                unset($item);
                $current->update(['validation' => $items]);
            }
        } catch (Throwable $e) {
            Log::error('同步后委托 TXT 清理失败', [
                'cert_id' => $cert->id,
                'exception' => $e::class,
            ]);
        }
    }

    /**
     * 处理订单的自动 TXT 写入（处理 validation 数组）
     *
     * @param  Order  $order  订单实例
     * @return bool 是否成功处理
     */
    public function handleOrder(Order $order): bool
    {
        $this->lastError = null;
        $cert = $order->latestCert;

        if (strtolower($cert->dcv['method'] ?? '') !== 'txt' || ! ($cert->dcv['is_delegate'] ?? false)) {
            $this->lastError = '订单未使用 TXT 委托验证';

            return false;
        }

        // 获取 validation 数组
        $validation = $cert->validation;

        if (empty($validation)) {
            $this->lastError = '订单验证记录为空';
            Log::info("订单 #$order->id validation为空或不是数组", [
                'order_id' => $order->id,
                'cert_id' => $cert->id,
            ]);

            return false;
        }

        // 即使旧订单已标记写入，也要核实其 ID 对应当条独立委托。
        [$txtRecordsByDelegation, $updatedValidation, $hasChanges, $this->lastError] = $this->collectTxtRecords($order);
        $checked = CnameDelegationService::filterValidationForOrder(
            $updatedValidation, $cert->alternative_names ?? '', $cert->dcv['ca'] ?? $order->product->ca ?? '',
            (int) $order->product->total_max === 1,
        );
        $complete = $checked !== [] && $this->allTxtRecordsProcessed($checked);
        if (! $hasChanges && $this->lastError === null && $complete) {
            return true;
        }

        // 批量写入TXT记录（按delegation分组）
        if (! empty($txtRecordsByDelegation)) {
            foreach ($txtRecordsByDelegation as $data) {
                $delegation = $data['delegation'];
                $tokens = $data['tokens'];

                $isSuccess = $this->dnsService->setTxtByLabel(
                    $data['proxy_domain'],
                    $delegation->label,
                    $tokens
                );

                if (! $isSuccess) {
                    $this->lastError = $this->dnsService->lastError() ?? '委托 TXT 写入失败';
                    Log::error("订单 #$order->id 批量写入TXT失败", [
                        'order_id' => $order->id,
                        'delegation_id' => $delegation->id,
                    ]);

                    return false;
                }
            }
        }

        // 保存更新后的validation
        if ($hasChanges) {
            // DNS 写入期间同步可能替换 host 或 token，旧快照的写入标记不能覆盖新记录。
            $affected = Cert::whereKey($cert->id)
                ->whereRaw('BINARY validation = ?', [$cert->getRawOriginal('validation')])
                ->whereHas('order', fn ($query) => $query->whereColumn('orders.latest_cert_id', 'certs.id'))
                ->update(['validation' => json_encode($updatedValidation, JSON_THROW_ON_ERROR)]);
            if ($affected === 0) {
                $this->lastError = '验证记录已变更，请重新检测';
            }

            return $affected === 1 && $this->lastError === null && $complete;
        }

        $this->lastError ??= '未找到可写入的委托 TXT 记录';

        return false;
    }

    /**
     * 判断是否需要处理委托
     *
     *
     * @return bool 是否需要处理委托
     */
    public function shouldProcessDelegation(Order $order): bool
    {
        [, , $hasChanges] = $this->collectTxtRecords($order);

        // 有变更就需要处理
        return $hasChanges;
    }

    /**
     * 收集需要写入的TXT记录（按delegation分组）
     *
     * @param  Order  $order  订单实例
     * @return array{0: array, 1: array, 2: bool, 3: ?string} [txtRecordsByDelegation, updatedValidation, hasChanges, error]
     */
    protected function collectTxtRecords(Order $order): array
    {
        $cert = $order->latestCert;
        $validation = $cert->validation;
        $ca = strtolower($cert->dcv['ca'] ?? $order->product->ca ?? '');
        $singleDomain = (int) $order->product->total_max === 1;

        // 同一逻辑委托可能存在历史目标快照，必须按委托与目标域共同分组。
        $txtRecordsByDelegation = [];
        // 更新后的validation数组，包含已标记auto_txt_written的记录
        $updatedValidation = $validation;
        // 是否有记录被处理的标记，用于判断是否需要保存cert
        $hasChanges = false;
        $error = null;

        $byDomain = [];
        foreach ($validation as $row) {
            $byDomain[DnsHost::normalize($row['domain'] ?? '')] = $row;
        }
        foreach (CnameDelegationService::filterValidationForOrder(
            $validation, $cert->alternative_names ?? '', $ca, $singleDomain,
        ) as $index => $item) {
            if (($item['is_delegate'] ?? null) === false
                || strtolower($item['method'] ?? 'txt') !== 'txt') {
                continue;
            }

            $domain = $item['domain'] ?? '';
            $value = $item['value'] ?? '';
            $host = $item['host'] ?? '';

            if (empty($domain) || empty($value)) {
                $error = '验证记录缺少域名或 TXT 值';
                Log::warning("订单 #$order->id validation[$index] 配置不完整", [
                    'order_id' => $order->id,
                    'index' => $index,
                    'host' => $host,
                    'domain' => $domain,
                    'value' => $value,
                ]);

                continue;
            }

            $host = $host === ''
                ? DnsHost::fromTemplate($cert->dcv['dns']['host'] ?? '', $domain)
                : DnsHost::owner($host, $domain, legacyCertum: $ca === 'certum', legacyBare: $ca !== 'certum');

            // 设置 host 和 token
            $token = $value;

            // 拆分 prefix 和 zone
            [$prefix, $zone] = $this->splitPrefixAndZone($host);

            if (! $prefix || ! $zone) {
                $error = '验证主机记录格式或前缀无效';
                Log::warning("订单 #$order->id validation[$index] 无法解析host", [
                    'order_id' => $order->id,
                    'index' => $index,
                    'host' => $host,
                ]);

                continue;
            }

            $requiredZone = CnameDelegationService::resolveZone($domain, $ca, $singleDomain);
            $requiredPrefix = CnameDelegationService::getDelegationPrefixForCa($ca);
            $exactSan = DomainUtil::convertToUnicode(DnsHost::normalize(preg_replace('/^\*\./', '', trim($domain))));
            // 历史 www 记录可能仍使用 SAN 展开前缀。
            if ($prefix !== $requiredPrefix || ($zone !== $requiredZone && $zone !== $exactSan)) {
                $error = '验证主机与委托域不匹配';

                continue;
            }

            $delegation = $this->delegationService->findExact($order->user_id, $requiredZone, $prefix);
            $previousId = $item['delegation_id'] ?? null;
            if (! $delegation && $previousId && ($cert->dcv['is_delegate'] ?? false)) {
                try {
                    $delegation = $this->delegationService->createOrGet(
                        $order->user_id,
                        $requiredZone,
                        $prefix,
                        inheritRootProxyDomain: in_array($cert->channel ?? '', ['auto', 'deploy'], true),
                    );
                } catch (\RuntimeException $e) {
                    $error = $e->getMessage();
                    Log::warning("订单 #$order->id validation[$index] 创建委托记录失败", [
                        'order_id' => $order->id,
                        'zone' => $requiredZone,
                        'error' => $error,
                    ]);

                    continue;
                }
            }
            if (! $delegation) {
                $error = '未匹配到委托配置';
                // 未命中委托配置（源分歧或真实配置缺口两种成因）：记 warning surface 静默 miss
                Log::warning("订单 #$order->id validation[$index] 未命中委托配置，TXT 不写", [
                    'order_id' => $order->id,
                    'zone' => $zone,
                    'domain' => $domain,
                    'ca' => $ca,
                ]);

                continue;
            }

            $sameBinding = (int) $previousId === $delegation->id;
            if ($sameBinding && ($item['auto_txt_written'] ?? false) === true) {
                continue;
            }
            $frozen = $sameBinding ? null : CnameDelegationService::frozenZoneTarget($delegation, $byDomain);
            $target = $frozen ?? $item['delegation_target'] ?? null;
            $writeProxyDomain = is_string($target) && $target !== ''
                ? $this->delegationService->proxyDomainFromTarget($delegation, $target)
                : $delegation->proxy_domain;
            if (! $sameBinding && $previousId && $frozen === null && $writeProxyDomain === null) {
                $writeProxyDomain = $delegation->proxy_domain;
            }
            if ($writeProxyDomain === null) {
                $error = '委托目标无效';
                Log::warning("订单 #$order->id validation[$index] 委托目标无效，TXT 不写", [
                    'order_id' => $order->id,
                    'delegation_id' => $delegation->id,
                ]);

                continue;
            }

            // 按委托分组并使用 validation 冻结的目标域写入。
            $delegationKey = $delegation->id.'|'.$writeProxyDomain;
            if (! isset($txtRecordsByDelegation[$delegationKey])) {
                $txtRecordsByDelegation[$delegationKey] = [
                    'delegation' => $delegation,
                    'proxy_domain' => $writeProxyDomain,
                    'tokens' => [],
                    'validationIndexes' => [],
                ];
            }

            $txtRecordsByDelegation[$delegationKey]['tokens'][] = $token;
            $txtRecordsByDelegation[$delegationKey]['validationIndexes'][] = $index;

            $item['auto_txt_written'] = true;
            $item['auto_txt_written_at'] = now()->toDateTimeString();
            $hasChanges = true;

            $item['delegation_id'] = $delegation->id;
            $item['delegation_zone'] = $delegation->zone;
            $item['delegation_target'] = $delegation->label.'.'.$writeProxyDomain;
            $item['delegation_valid'] = $delegation->valid && $writeProxyDomain === $delegation->proxy_domain;
            $item['host'] = DnsHost::relative(DnsHost::normalize("$prefix.$requiredZone"), $domain);
            if (! $sameBinding) {
                unset($item['verified'], $item['error']);
            }
            $updatedValidation[$index] = $item;
        }

        return [$txtRecordsByDelegation, $updatedValidation, $hasChanges, $error];
    }

    /**
     * 检查是否所有TXT记录都已处理
     *
     * @param  array  $validation  验证数组
     * @return bool 是否所有记录都已处理
     */
    public function allTxtRecordsProcessed(array $validation): bool
    {
        foreach ($validation as $item) {
            if (! isset($item['auto_txt_written'])
                || $item['auto_txt_written'] !== true) {
                return false;
            }
        }

        return true;
    }

    /**
     * 拆分 host 为 prefix 和 zone
     *
     * 例如: _dnsauth.example.com => ['_dnsauth', 'example.com']
     *
     * @param  string  $host  完整主机名
     * @return array{0: string|null, 1: string|null} [prefix, zone]
     */
    protected function splitPrefixAndZone(string $host): array
    {
        $host = strtolower(DomainUtil::convertToUnicode($host));

        $parts = explode('.', $host);

        if (count($parts) < 3) {
            // 至少需要 3 部分：prefix.domain.tld
            return [null, null];
        }

        // 第一部分作为 prefix
        $prefix = array_shift($parts);

        // 剩余部分作为 zone
        $zone = implode('.', $parts);

        // 验证 prefix 是否为支持的类型（从 config 派生白名单，全 ca_map 驱动）
        if (! in_array($prefix, CnameDelegationService::supportedPrefixes(), true)) {
            return [null, null];
        }

        return [$prefix, $zone];
    }
}
