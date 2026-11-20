<?php

declare(strict_types=1);

namespace App\Services\Order\Utils;

use App\Services\Delegation\CnameDelegationService;
use App\Services\Delegation\DnsResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** 按订单要求的完整主机查询原始 DNS 记录，保留记录实际所属的主机。 */
final class DnsValidation
{
    public static function verify(array $validation, string $ca, bool $single, array $dcv, string $domains, array $urls): array
    {
        $delegated = ! empty($dcv['is_delegate']);
        $orderMethod = strtolower($dcv['method'] ?? $validation[0]['method'] ?? '');
        $domains = $domains ?: implode(',', array_column($validation, 'domain'));
        $names = array_filter(explode(',', $domains));
        if ($single && $delegated) {
            $names = CnameDelegationService::requiredZones($domains, $ca, true);
        } elseif ($single) {
            $names = array_map(fn (string $name): string => DnsHost::validationZone($name, $ca, true, $orderMethod), $names);
        }
        // 多域产品保留 SAN 原名。通配符和根域能查同一主机，但可有两条独立挑战。
        $missing = array_fill_keys(array_map(DnsHost::normalize(...), $names), true);
        $required = $missing;
        $templateValue = count($missing) === 1 ? ($dcv['dns']['value'] ?? '') : '';
        $records = [];
        foreach ($validation as $item) {
            $method = strtolower($item['method'] ?? $orderMethod);
            $domain = $item['domain'] ?? '';
            if ($delegated && $single && strtolower($ca) === 'certum') {
                $name = DnsHost::normalize($domain);
                $root = DnsHost::validationZone($domain, $ca, true, 'txt');
                if ($name === 'www.'.$root && isset($required[$root]) && ! isset($required[$name])) {
                    continue;
                }
            }
            $token = $item['value'] ?? $templateValue;
            if ($method !== $orderMethod || ! in_array($method, ['txt', 'cname'], true) || $token === '' || $domain === '') {
                return self::incomplete();
            }
            if ($delegated) {
                $zone = DnsHost::normalize($item['delegation_zone'] ?? '');
                $expectedZone = DnsHost::normalize(CnameDelegationService::resolveZone($domain, $ca, $single));
                $target = DnsHost::normalize($item['delegation_target'] ?? '');
                if ($zone !== $expectedZone || empty($item['delegation_id']) || $target === '' || ($item['is_delegate'] ?? true) === false) {
                    return self::incomplete();
                }
                $prefix = CnameDelegationService::getDelegationPrefixForCa($ca);
                $records[] = [$prefix.'.'.$zone, 'CNAME', $target, true];
                $records[] = [$target, 'TXT', $token, true];
            } else {
                $zone = DnsHost::validationZone($domain, $ca, $single, $method);
                $host = DnsHost::validationOwner($item['host'] ?? $dcv['dns']['host'] ?? '', $domain, $ca, $single, $method);
                if ($host === '') {
                    return self::incomplete();
                }
                $records[] = [$host, strtoupper($method), $token, $method === 'cname'];
            }
            unset($missing[$single ? $zone : DnsHost::normalize($domain)]);
        }

        if (! $records || $missing) {
            return self::incomplete();
        }

        $lookups = [];
        $unreachable = false;
        foreach ($records as [$owner, $type, $expected, $direct]) {
            $matched = false;
            $remoteAnswered = false;
            foreach ([...$urls, null] as $url) {
                $key = ($url ?? '').'|'.$type.'|'.$owner;
                if (! array_key_exists($key, $lookups)) {
                    $lookups[$key] = $url === null
                        ? app(DnsResolver::class)->queryRecords($owner, $type)
                        : self::queryRemote($url, $owner, $type);
                }
                $answers = $lookups[$key];
                $remoteAnswered = $remoteAnswered || ($url !== null && $answers !== null);
                if (self::matches($answers ?? [], $owner, $type, $expected, $direct)) {
                    $matched = true;
                    break;
                }
            }
            $remoteDown = $urls !== [] && ! $remoteAnswered;
            if (! $matched) {
                return ['code' => 0, 'msg' => "DNS 验证未通过：$owner $type"] + ($remoteDown ? ['dns_tools_down' => true] : []);
            }
            $unreachable = $unreachable || $remoteDown;
        }

        return ['code' => 1, 'msg' => $urls === [] ? '本地 DCV 验证通过' : 'DCV 验证通过', 'errors' => []]
            + ($unreachable ? ['dns_tools_down' => true] : []);
    }

    private static function incomplete(): array
    {
        return ['code' => 0, 'msg' => '域名验证记录尚未齐全', 'sync_required' => true];
    }

    private static function queryRemote(string $url, string $owner, string $type): ?array
    {
        try {
            $response = Http::withoutVerifying()->timeout(3)->post($url.'/api/dns/query', ['domain' => $owner, 'type' => $type]);
            $records = $response->json('data.records');

            return $response->successful() && $response->json('code') === 1 && is_array($records) ? $records : null;
        } catch (ConnectionException) {
            return null;
        }
    }

    public static function matches(array $records, string $owner, string $type, string $expected, bool $direct): bool
    {
        if ($expected === '') {
            return false;
        }
        foreach ($records as $record) {
            if (($record['type'] ?? '') !== $type || ! is_string($record['value'] ?? null)
                || ($direct && (! is_string($record['name'] ?? null) || DnsHost::normalize($record['name']) !== $owner))) {
                continue;
            }
            $value = $record['value'];
            if ($type === 'TXT' && strlen($value) >= 2 && str_starts_with($value, '"') && str_ends_with($value, '"')) {
                $value = substr($value, 1, -1);
            }
            if ($type === 'CNAME' ? DnsHost::normalize($value) === DnsHost::normalize($expected) : $value === $expected) {
                return true;
            }
        }

        return false;
    }
}
