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

    /**
     * The readers with which chat apps and social networks fetch the headline, summary and picture they show under a link
     * (WhatsApp; Facebook, also used by Instagram, Messenger and iMessage; Telegram, X, LinkedIn, Slack, Discord, Skype, Viber).
     * WhatsApp and Viber only at the very start: their own browsers, used by people, carry the name further on.
     */
    private const LINK_PREVIEW = '/^whatsapp\/|^viber|facebookexternalhit|facebot|telegrambot|twitterbot|linkedinbot|slackbot|discordbot|skypeuripreview/i';

    public function isLinkPreview(?string $userAgent): bool
    {
        return preg_match(self::LINK_PREVIEW, (string) $userAgent) === 1;
    }

    public function isBot(?string $userAgent): bool
    {
        $userAgent = trim((string) $userAgent);

        return $userAgent === '' || preg_match(self::PATTERN, $userAgent) === 1;
    }
}
