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

    /**
     * 计算单域名与多域名产品的实际验证域：
     * - 多域名产品始终按各 SAN 精确绑定（通配符去除 *.）；
     * - 单域名产品仅直属 www.<root> 存在根域回落：非 Certum 品牌（TXT/CNAME/委托）与 Certum 直接 TXT 回落根域，
     *   Certum 单域名委托的 www 不回落根域（需同时配置根域与 www），其余普通子域与子域通配符均按精确主机绑定。
     */
    public static function validationZone(string $domain, string $ca, bool $single, string $method): string
    {
        $name = self::normalize($domain);
        $domain = preg_replace('/^\*\./', '', $name);
        if (! $single) {
            return $domain;
        }

        $root = self::normalize(DomainUtil::getRootDomain($domain));

        return $name === 'www.'.$root && (strtolower($ca) !== 'certum' || strtolower($method) === 'txt')
            ? $root : $domain;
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
