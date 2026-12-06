<?php

namespace Sunmingyang\MessagePusher\Support;

use Symfony\Component\HttpFoundation\IpUtils;

/**
 * 出站目标主机判定：拒绝回环/私网/链路本地/保留地址/CGNAT(Tailscale)/组播及畸形 IP 形态。
 */
final class HostGuard
{
    /** @var (callable(string):list<string>)|null */
    private static $resolver = null;

    public static function isPublicHost(string $host): bool
    {
        return self::resolvePublicIps($host) !== [];
    }

    /** @return list<string> */
    public static function resolvePublicIps(string $host): array
    {
        if (! self::isPublicHostLiteral($host)) {
            return [];
        }

        $h = trim(rtrim(strtolower(trim($host)), '.'), '[]');
        if (filter_var($h, FILTER_VALIDATE_IP) !== false) {
            return [$h];
        }

        $addresses = self::resolve($h);
        if ($addresses === []) {
            return [];
        }

        foreach ($addresses as $address) {
            if (! self::isPublicIp($address)) {
                return [];
            }
        }

        return $addresses;
    }

    /** @param  (callable(string):list<string>)|null  $resolver */
    public static function resolveUsing(?callable $resolver): void
    {
        self::$resolver = $resolver;
    }

    public static function isPublicHostLiteral(string $host): bool
    {
        $h = strtolower(trim($host));
        $h = trim(rtrim($h, '.'), '[]');

        if ($h === '') {
            return false;
        }
        if ($h === 'localhost' || str_ends_with($h, '.localhost') || $h === 'metadata.google.internal') {
            return false;
        }

        if (filter_var($h, FILTER_VALIDATE_IP) !== false) {
            return self::isPublicIp($h);
        }

        // 拦截十进制/十六进制/缩写 IP 形态（如 2130706433、0x7f.0.0.1、127.1）
        if (preg_match('/^[0-9a-fx.]+$/i', $h) === 1 && preg_match('/^[0-9]/', $h) === 1) {
            return false;
        }

        return preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $h) === 1;
    }

    private static function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        return ! IpUtils::checkIp($ip, ['100.64.0.0/10', 'ff00::/8']);
    }

    /** @return list<string> */
    private static function resolve(string $host): array
    {
        if (self::$resolver !== null) {
            return array_values((array) (self::$resolver)($host));
        }

        $addresses = @gethostbynamel($host) ?: [];
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (isset($record['ipv6'])) {
                $addresses[] = (string) $record['ipv6'];
            }
        }

        return array_values(array_unique(array_filter($addresses, static fn ($a): bool => is_string($a) && $a !== '')));
    }
}
