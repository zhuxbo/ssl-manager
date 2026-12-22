<?php

declare(strict_types=1);

namespace Plugins\Easy\Services;

use App\Models\Cert;
use App\Models\Product;
use App\Services\Delegation\CnameDelegationService;
use App\Services\Order\Utils\DnsHost;
use App\Services\Order\Utils\DomainUtil;

class EasyDnsRecords
{
    public function forCertificate(Cert $cert, Product $product, int $userId): array
    {
        $dcv = $cert->dcv ?? [];
        $items = $cert->validation ?? [];
        $delegate = ! empty($dcv['is_delegate']);
        $method = strtolower($dcv['method'] ?? $items[0]['method'] ?? '');
        if (! $delegate && ! in_array($method, ['cname', 'txt'], true)) {
            return [];
        }

        $ca = strtolower($dcv['ca'] ?? $product->ca);
        $single = (int) $product->total_max === 1;
        $sans = $cert->alternative_names ?: ($cert->common_name ?: implode(',', array_column($items, 'domain')));
        $required = array_filter(array_map('trim', explode(',', $sans)));
        $initial = ! $items && ! $delegate;
        $expected = [];
        foreach ($required as $domain) {
            $key = $initial ? DnsHost::validationZone($domain, $ca, $single, $method) : DnsHost::normalize($domain);
            $expected[$key] = $domain;
        }
        $onlyName = count($expected) === 1 ? array_key_first($expected) : null;
        $alias = $onlyName ? DnsHost::validationZone($onlyName, $ca, $single, $delegate ? 'delegation' : $method) : null;

        $dns = $dcv['dns'] ?? [];
        if (count($expected) > 1) {
            unset($dns['value']);
        }
        $missing = $expected;
        $snapshots = [];
        foreach ($items as $item) {
            $name = DnsHost::normalize($item['domain'] ?? '');
            $key = $name;
            if ($name === $alias || $onlyName === '*.'.$name) {
                $key = $onlyName;
                $item['domain'] = $expected[$key];
            }
            if (isset($expected[$key])) {
                unset($missing[$key]);
                $snapshots[] = $item;
            }
        }
        foreach ($missing as $domain) {
            // 有逐域挑战时，不能拿其他 SAN 的 token 填充缺失行。
            $snapshots[] = ['domain' => $domain, 'value' => $initial ? ($dns['value'] ?? '') : ''];
        }

        $records = [];
        foreach ($snapshots as $item) {
            $domain = $item['domain'];
            $currentMethod = strtolower($item['method'] ?? $method) === $method;
            $target = '';
            if ($delegate) {
                $zone = CnameDelegationService::resolveZone($domain, $ca, $single);
                $owner = DnsHost::normalize(CnameDelegationService::getDelegationPrefixForCa($ca).'.'.$zone);
                if ($currentMethod && ($item['is_delegate'] ?? true)) {
                    $target = $this->frozenTarget($item, $userId, $ca, $single);
                }
            } else {
                $owner = DnsHost::validationOwner($item['host'] ?? $dns['host'] ?? '', $domain, $ca, $single, $method);
            }
            $records[] = [
                'domain' => $domain,
                'zone' => DnsHost::normalize(DomainUtil::getRootDomain($domain)),
                'owner' => $owner,
                'host' => $owner === '' ? '' : DnsHost::relative($owner, $domain),
                'method' => $method,
                'value' => $currentMethod ? ($item['value'] ?? $dns['value'] ?? '') : '',
                'is_delegate' => $delegate,
                'delegation_target' => $target,
                'direct_txt' => false,
            ];
        }

        return $records;
    }

    private function frozenTarget(array $item, int $userId, string $ca, bool $single): string
    {
        $bound = app(CnameDelegationService::class)->findBound($userId, $item, $ca, $single);
        if (! $bound || DnsHost::normalize($item['delegation_zone'] ?? '') !== DnsHost::normalize($bound->zone)) {
            return '';
        }
        $frozen = DnsHost::normalize($item['delegation_target'] ?? '');

        return str_starts_with($frozen, strtolower($bound->label).'.') ? $frozen : '';
    }
}
