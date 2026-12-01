<?php

namespace App\Services\Analytics;

/**
 * Where a visit came from: a campaign tag (?utm_source=…) when present, otherwise the referring site,
 * grouped under familiar names. Visits with no referrer are "Direct or app": typed addresses, bookmarks,
 * and links opened from apps such as WhatsApp, which do not pass a referrer.
 */
class TrafficSource
{
    public const DIRECT = 'Direct or app';

    /** Host suffix => display name. Checked in order, so more specific entries come first. */
    private const KNOWN = [
        'news.google.' => 'Google News',
        'mail.google.com' => 'Email',
        'com.google.android.gm' => 'Email',
        'googlequicksearchbox' => 'Google',
        'google.' => 'Google',
        'bing.com' => 'Bing',
        'yahoo.' => 'Yahoo',
        'duckduckgo.com' => 'DuckDuckGo',
        'facebook.com' => 'Facebook',
        'fb.com' => 'Facebook',
        'fb.me' => 'Facebook',
        'instagram.com' => 'Instagram',
        't.co' => 'X (Twitter)',
        'twitter.com' => 'X (Twitter)',
        'x.com' => 'X (Twitter)',
        'linkedin.com' => 'LinkedIn',
        'lnkd.in' => 'LinkedIn',
        'whatsapp.com' => 'WhatsApp',
        'wa.me' => 'WhatsApp',
        't.me' => 'Telegram',
        'telegram.org' => 'Telegram',
        'youtube.com' => 'YouTube',
        'tiktok.com' => 'TikTok',
        'nairaland.com' => 'Nairaland',
        'reddit.com' => 'Reddit',
        'chatgpt.com' => 'ChatGPT',
        'perplexity.ai' => 'Perplexity',
        'outlook.' => 'Email',
    ];

    /** Campaign tags (?utm_source=whatsapp) => display name. */
    private const CAMPAIGN = [
        'whatsapp' => 'WhatsApp', 'facebook' => 'Facebook', 'fb' => 'Facebook', 'instagram' => 'Instagram',
        'twitter' => 'X (Twitter)', 'x' => 'X (Twitter)', 'telegram' => 'Telegram', 'linkedin' => 'LinkedIn',
        'tiktok' => 'TikTok', 'youtube' => 'YouTube', 'google' => 'Google', 'newsletter' => 'Newsletter', 'email' => 'Email',
    ];

    /** @return string|null the source name, or null for navigation inside this site */
    public static function classify(?string $referrer, ?string $utmSource, string $ownHost): ?string
    {
        $utm = strtolower(trim((string) $utmSource));
        if ($utm !== '' && preg_match('/^[a-z0-9._ -]{1,40}$/', $utm)) {
            // Only known campaign names are kept, so made-up tags cannot fill the report.
            return self::CAMPAIGN[$utm] ?? 'Other campaign';
        }

        $referrer = trim((string) $referrer);
        if ($referrer === '') {
            return self::DIRECT;
        }
        if (str_starts_with($referrer, 'android-app://')) {
            $host = strtolower(strtok((string) substr($referrer, strlen('android-app://')), '/') ?: '');
        } else {
            $host = strtolower((string) parse_url($referrer, PHP_URL_HOST));
        }
        if ($host === '') {
            return self::DIRECT;
        }
        $host = preg_replace('/^(www|m|l|lm|mobile)\./', '', $host);
        $own = preg_replace('/^www\./', '', strtolower($ownHost));
        if ($host === $own || str_ends_with($host, '.'.$own)) {
            return null;
        }

        return self::name($host) ?? mb_substr($host, 0, 120);
    }

    private static function name(string $host): ?string
    {
        foreach (self::KNOWN as $needle => $name) {
            // "google." matches any Google country domain; "t.co" matches t.co and *.t.co, never "ft.co".
            $matches = str_ends_with($needle, '.') || ! str_contains($needle, '.')
                ? str_contains($host, $needle)
                : $host === $needle || str_ends_with($host, '.'.$needle);
            if ($matches) {
                return $name;
            }
        }

        return null;
    }
}
