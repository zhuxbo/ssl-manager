<?php

declare(strict_types=1);

namespace App\Services\Order\Utils;

final class DnsHost
{
    public static function normalize(string $name): string
    {
        return strtolower(DomainUtil::convertToAscii(rtrim(trim($name), '.')));
    }

    public static function owner(string $host, string $domain, bool $legacyCertum = false, bool $legacyBare = false): string
    {
        $absolute = str_ends_with(trim($host), '.');
        $host = self::normalize($host);
        $domain = self::normalize(preg_replace('/^\*\./', '', trim($domain)));
        if ($host === '' || $domain === '') {
            return '';
        }
        $root = self::normalize(DomainUtil::getRootDomain($domain));
        if ($root === '') {
            return '';
        }

        if ($absolute || $host === $root || str_ends_with($host, '.'.$root)) {
            return $host;
        }

        if (($legacyCertum && $host === '_certum') || ($legacyBare && ! str_contains($host, '.'))) {
            return $host === '@' ? $domain : $host.'.'.$domain;
        }

        return $host === '@' ? $root : $host.'.'.$root;
    }

    /** Transform the order-level prefix into the owner of one validation record. */
    public static function fromTemplate(string $host, string $domain): string
    {
        $absolute = str_ends_with(trim($host), '.');
        $host = self::normalize($host);
        $domain = self::normalize(preg_replace('/^\*\./', '', trim($domain)));
        if ($host === '' || $domain === '') {
            return '';
        }

        if ($absolute) {
            return $host;
        }
        if (str_contains($host, '.')) {
            return self::owner($host, $domain);
        }

        return $host === '@' ? $domain : $host.'.'.$domain;
    }

    /** 唯一通配符的挑战可能省略星号。先还原 SAN，避免 *.www 被当作直属 www 再次回落。 */
    public static function restoreWildcardSan(array $rows, string $domains): array
    {
        $san = trim($domains);
        if (! str_starts_with($san, '*.') || str_contains($san, ',')) {
            return $rows;
        }

        $base = self::normalize(substr($san, 2));
        foreach ($rows as $index => $row) {
            if (self::normalize($row['domain'] ?? '') === $base) {
                $rows[$index]['domain'] = $san;
            }
        }

        return $rows;
    }

    /** 直接验证统一使用注册根域。委托仅回落直属 www，通配符只去掉星号。 */
    public static function validationZone(string $domain, string $ca, bool $single, string $method): string
    {
        $name = self::normalize($domain);
        $root = self::normalize(DomainUtil::getRootDomain($name));
        if (in_array(strtolower($method), ['txt', 'cname'], true)) {
            return $root;
        }

        if (str_starts_with($name, '*.')) {
            return substr($name, 2);
        }

        return $name === 'www.'.$root ? $root : $name;
    }

    /** 从历史裸前缀、根域相对记录或 FQDN 得到当前产品实际要求查询的主机。 */
    public static function validationOwner(string $host, string $domain, string $ca, bool $single, string $method): string
    {
        $zone = self::validationZone($domain, $ca, $single, $method);
        $domain = self::normalize(preg_replace('/^\*\./', '', trim($domain)));
        $root = self::normalize(DomainUtil::getRootDomain($domain));
        if ($domain === '' || $root === '') {
            return '';
        }

        $certum = strtolower($ca) === 'certum';
        if ($certum) {
            return '_certum.'.$zone;
        }

        $name = self::normalize($host);
        if ($name === '') {
            return '';
        }
        if ($name === '@') {
            return $zone;
        }

        $owner = self::owner($host, $domain);
        // 从最长 SAN 后缀开始移除，避免 _token.api 或完整主机名重复追加子域。
        for ($suffix = $domain; ; $suffix = substr($suffix, strpos($suffix, '.') + 1)) {
            if ($owner === $suffix) {
                return $zone;
            }
            if (str_ends_with($owner, '.'.$suffix)) {
                return substr($owner, 0, -strlen($suffix)).$zone;
            }
            if ($suffix === $root || ! str_contains($suffix, '.')) {
                return '';
            }
        }
    }

    public static function relative(string $owner, string $domain): string
    {
        $root = self::normalize(DomainUtil::getRootDomain(self::normalize($domain)));
        if ($owner === $root) {
            return '@';
        }

        return str_ends_with($owner, '.'.$root) ? substr($owner, 0, -strlen($root) - 1) : $owner;
    }
}
