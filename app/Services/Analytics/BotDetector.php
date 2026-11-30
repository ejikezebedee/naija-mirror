<?php

namespace App\Services\Analytics;

/**
 * Heuristic, user-agent based classification of automated requests. It catches
 * declared crawlers and common tools; it cannot detect bots that impersonate
 * browsers. Reported figures say so.
 */
class BotDetector
{
    private const PATTERN = '/bot|crawl|spider|slurp|fetch|scan|monitor|preview|facebookexternalhit|embedly|headless|python-requests|python-urllib|curl\/|wget|httpclient|okhttp|go-http-client|java\/|libwww|axios|node-fetch|lighthouse|pagespeed|gtmetrix|semrush|ahrefs|mj12|dotbot|petalbot|bytespider|gptbot|claudebot|ccbot|amazonbot|applebot|bingpreview|yandex|baidu|duckduck|whatsapp|telegram|discord|slack|skype/i';

    public function isBot(?string $userAgent): bool
    {
        $userAgent = trim((string) $userAgent);

        return $userAgent === '' || preg_match(self::PATTERN, $userAgent) === 1;
    }
}
