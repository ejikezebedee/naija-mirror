<?php

namespace App\Services\Analytics;

/** Coarse device, browser and system names from a user-agent string. Only these labels are stored. */
class UserAgentInfo
{
    public static function device(string $ua): string
    {
        return match (true) {
            (bool) preg_match('/iPad|Tablet|PlayBook|Silk|Kindle|Android(?!.*Mobile)/i', $ua) => 'Tablet',
            (bool) preg_match('/Mobi|iPhone|iPod|Android|Opera Mini|KaiOS|BlackBerry|IEMobile/i', $ua) => 'Mobile',
            default => 'Desktop',
        };
    }

    public static function browser(string $ua): string
    {
        $browsers = [
            'Facebook app' => '/FBAN|FBAV|FB_IAB/',
            'Instagram app' => '/Instagram/',
            'Opera Mini' => '/Opera Mini|OPiOS.*Mini/i',
            'Opera' => '/OPR\/|Opera|OPiOS/',
            'Edge' => '/Edg(e|A|iOS)?\//',
            'Samsung Internet' => '/SamsungBrowser/',
            'UC Browser' => '/UCBrowser|UCWEB/',
            'Firefox' => '/Firefox|FxiOS/',
            'Chrome' => '/Chrome|CriOS/',
            'Safari' => '/Safari/',
        ];
        foreach ($browsers as $name => $pattern) {
            if (preg_match($pattern, $ua)) {
                return $name;
            }
        }

        return 'Other';
    }

    public static function os(string $ua): string
    {
        $systems = [
            'Android' => '/Android/',
            'iPhone / iPad' => '/iPhone|iPad|iPod|iOS/',
            'Windows' => '/Windows/',
            'Mac' => '/Mac OS X|Macintosh/',
            'KaiOS' => '/KAIOS/i',
            'ChromeOS' => '/CrOS/',
            'Linux' => '/Linux/',
        ];
        foreach ($systems as $name => $pattern) {
            if (preg_match($pattern, $ua)) {
                return $name;
            }
        }

        return 'Other';
    }
}
