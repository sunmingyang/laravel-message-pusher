<?php

namespace Sunmingyang\MessagePusher\Support;

/**
 * 出站 Webhook URL 守卫：校验公网地址并生成禁用重定向与锁定公网 IP 的 HTTP 选项（防 SSRF / DNS Rebinding）。
 */
final class PublicUrlGuard
{
    public static function isPublicHttpUrl(string $url): bool
    {
        return self::resolvePublicHttpTarget($url) !== null;
    }

    public static function isPublicHttpUrlLiteral(string $url): bool
    {
        $parsed = self::parseHttpUrl($url);

        return $parsed !== null && HostGuard::isPublicHostLiteral($parsed['host']);
    }

    /** @return array{url: string, host: string, port: int, ip: string}|null */
    public static function resolvePublicHttpTarget(string $url): ?array
    {
        $parsed = self::parseHttpUrl($url);
        if ($parsed === null) {
            return null;
        }

        $ips = HostGuard::resolvePublicIps($parsed['host']);
        if ($ips === []) {
            return null;
        }

        return [
            'url' => $url,
            'host' => $parsed['host'],
            'port' => $parsed['port'],
            'ip' => $ips[0],
        ];
    }

    /**
     * @param  array{host: string, port: int, ip: string}  $target
     * @return array<string, mixed>
     */
    public static function pinnedHttpOptions(array $target): array
    {
        $options = ['allow_redirects' => false];
        if (filter_var($target['host'], FILTER_VALIDATE_IP) === false) {
            $pinnedIp = str_contains($target['ip'], ':') ? "[{$target['ip']}]" : $target['ip'];
            $options['curl'] = [
                CURLOPT_RESOLVE => ["{$target['host']}:{$target['port']}:{$pinnedIp}"],
            ];
        }

        return $options;
    }

    /** @return array{scheme: string, host: string, port: int}|null */
    private static function parseHttpUrl(string $url): ?array
    {
        if ($url === '' || preg_match('/[\x00-\x20\\\\]/', $url) === 1) {
            return null;
        }

        $parts = parse_url($url);
        if (! is_array($parts)) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        if ($port < 1 || $port > 65535) {
            return null;
        }

        return ['scheme' => $scheme, 'host' => $host, 'port' => $port];
    }
}
