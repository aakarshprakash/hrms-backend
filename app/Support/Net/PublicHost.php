<?php

namespace App\Support\Net;

/**
 * SSRF guard for addresses an organisation admin can type in (biometric API URL, SMTP host):
 * they must not point at this server, the private network or cloud metadata (169.254.169.254).
 */
final class PublicHost
{
    /** The host's IPs when every one of them is public; null when it resolves to none (left to fail on connect). */
    public static function resolve(string $host): ?array
    {
        $host = trim($host, '[]');
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : self::lookup($host);

        if ($ips === []) {
            return null;
        }
        foreach ($ips as $ip) {
            // IPv4-mapped IPv6 (::ffff:127.0.0.1) is judged by its IPv4 part.
            $ip = preg_replace('/^::ffff:(\d+\.\d+\.\d+\.\d+)$/i', '$1', $ip);
            $linkLocal6 = preg_match('/^fe[89ab]/i', $ip) === 1;
            if ($linkLocal6 || ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new \InvalidArgumentException('That address points to a private or local network, which is not allowed.');
            }
        }

        return $ips;
    }

    public static function allowed(string $host): bool
    {
        try {
            self::resolve($host);

            return true;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    /** An https:// URL whose host is public. */
    public static function allowedUrl(string $url): bool
    {
        $parts = parse_url($url);

        return ($parts['scheme'] ?? '') === 'https' && ! empty($parts['host']) && self::allowed($parts['host']);
    }

    private static function lookup(string $host): array
    {
        $v4 = gethostbynamel($host) ?: [];
        $v6 = array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6');

        return array_merge($v4, $v6);
    }
}
