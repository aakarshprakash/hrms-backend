<?php

namespace App\Support\Auth;

/**
 * A short, human label for a browser user agent ("Chrome on Windows"), used
 * to name sessions in the signed-in devices list and in login alerts.
 * shortcut: substring sniffing, not a full UA parser; good enough for a label, never used for security decisions.
 */
final class DeviceLabel
{
    public static function from(?string $userAgent): string
    {
        $ua = (string) $userAgent;
        if ($ua === '') {
            return 'Unknown device';
        }

        $os = self::os($ua);
        $browser = self::browser($ua);

        return $os ? "{$browser} on {$os}" : $browser;
    }

    private static function browser(string $ua): string
    {
        return match (true) {
            str_contains($ua, 'Edg/') => 'Edge',
            str_contains($ua, 'OPR/') => 'Opera',
            str_contains($ua, 'SamsungBrowser') => 'Samsung Internet',
            str_contains($ua, 'Firefox/'), str_contains($ua, 'FxiOS') => 'Firefox',
            str_contains($ua, 'Chrome/'), str_contains($ua, 'CriOS') => 'Chrome',
            str_contains($ua, 'Safari/') => 'Safari',
            str_contains($ua, 'okhttp'), str_contains($ua, 'Dalvik'), str_contains($ua, 'CFNetwork'), str_contains($ua, 'Expo') => 'App',
            default => 'Browser',
        };
    }

    private static function os(string $ua): ?string
    {
        // Order matters: iOS agents mention "Mac OS X", Android agents mention "Linux".
        return match (true) {
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Android'), str_contains($ua, 'Dalvik'), str_contains($ua, 'okhttp') => 'Android',
            str_contains($ua, 'iPhone'), str_contains($ua, 'iPad'), str_contains($ua, 'CFNetwork') => 'iOS',
            str_contains($ua, 'CrOS') => 'ChromeOS',
            str_contains($ua, 'Macintosh'), str_contains($ua, 'Mac OS X') => 'macOS',
            str_contains($ua, 'Linux') => 'Linux',
            default => null,
        };
    }
}
