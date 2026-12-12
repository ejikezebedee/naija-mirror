<?php

/*
| Reader comments: moderation and anti-spam settings (see docs/COMMENTS.md).
|
| Comments are switched on site-wide in Publisher settings ("features.comments") and per article by an
| editor. Everything below is self-hosted; nothing contacts an outside service unless the optional
| Turnstile add-on is switched on (it is OFF by default and needs the owner's approval first).
*/

return [

    // Secret used to make the one-way codes of email and network addresses. Defaults to a value derived
    // from APP_KEY. If either changes, existing bans and "trusted commenter" status stop matching.
    'hash_key' => env('COMMENTS_HASH_KEY'),

    // Length limits (characters).
    'name_max' => 60,
    'body_min' => 5,
    'body_max' => 2000,

    // Top-level comments shown per page under an article (replies are shown with their comment).
    'per_page' => (int) env('COMMENTS_PER_PAGE', 30),

    // Rate limits. Strict per email address (one person). Generous per network address, because many readers
    // can share one address (mobile carriers, offices): above network_per_hour a comment is held for a moderator,
    // and only above network_max_per_hour is it refused. Every attempt is counted before it is checked, so
    // requests sent at the same moment cannot all get through.
    'rate' => [
        'min_interval_seconds' => (int) env('COMMENTS_MIN_INTERVAL', 30),
        'per_hour' => (int) env('COMMENTS_PER_HOUR', 10),
        'network_per_hour' => (int) env('COMMENTS_NETWORK_PER_HOUR', 30),
        'network_max_per_hour' => (int) env('COMMENTS_NETWORK_MAX_PER_HOUR', 120),
    ],

    // Moderation queue protection. per_network_pending: comments one wider network (IPv6 /48, or one IPv4
    // address) may have waiting for a moderator at the same time; per_network_hour: held comments accepted per hour
    // from one wider network. Both work against floods that rotate email addresses, and the first stops one network
    // from filling the queue over many hours. strict_threshold: when this many comments wait for a moderator,
    // comments from new (not yet trusted) commenters are paused until the queue is worked down (0 = never); a flood
    // from one network can be cleared with "Reject all waiting comments from this network".
    'queue' => [
        'per_network_pending' => (int) env('COMMENTS_QUEUE_PER_NETWORK_PENDING', 10),
        'per_network_hour' => (int) env('COMMENTS_QUEUE_PER_NETWORK_HOUR', 30),
        'strict_threshold' => (int) env('COMMENTS_QUEUE_STRICT_THRESHOLD', 300),
    ],

    // Signed form token: a form sent sooner than this after the page was opened is refused (bots fill
    // forms instantly); a form older than max_age_minutes must be sent again from a fresh page.
    'token' => [
        'min_seconds' => (int) env('COMMENTS_MIN_SECONDS', 3),
        'max_age_minutes' => (int) env('COMMENTS_TOKEN_MAX_AGE', 360),
    ],

    // Small proof-of-work puzzle solved by the reader's browser (public/assets/comments.js). A comment
    // without a valid solution (JavaScript off, or a bot) is not refused: it goes to the moderation queue.
    'pow' => [
        'enabled' => (bool) env('COMMENTS_POW', true),
        // 1 to 20 (higher values are lowered to 20, what the browser script is prepared to solve).
        'bits' => (int) env('COMMENTS_POW_BITS', 14),
    ],

    // Comments with more links than this are held for moderation.
    'max_links' => (int) env('COMMENTS_MAX_LINKS', 1),

    // The same text from the same person (same email address) within this many hours is refused as a duplicate
    // (a second send within 2 minutes, such as a double click, is simply acknowledged); the same text from anyone
    // else in that time, including readers on the same network address, is held for moderation.
    'duplicate_hours' => 24,

    // Number of reports from different networks (IPv4 /24, IPv6 /48) that hides a published comment until a
    // moderator looks at it. Only reports with the browser check count, at most one per page view, and each
    // network's reports count towards hiding for at most report_daily_per_network comments a day. A comment a
    // moderator has already published is never hidden by reports again. Every report is still shown to moderators.
    'report_threshold' => (int) env('COMMENTS_REPORT_THRESHOLD', 3),
    'report_daily_per_network' => (int) env('COMMENTS_REPORTS_PER_NETWORK_DAY', 10),

    // Close comment threads automatically this many days after publication (0 = never). A moderator can
    // reopen such a thread; that overrides the automatic closing for that story.
    'close_after_days' => (int) env('COMMENTS_CLOSE_AFTER_DAYS', 0),

    // Network-address codes on comments and reports are removed after this many days. A network ban keeps
    // its code for as long as the ban lasts (permanent bans: until lifted).
    'ip_retention_days' => 90,

    /*
    | Word and pattern lists (case-insensitive PHP regular expressions, without delimiters).
    | "blocked": the comment is refused. "review": the comment is held for a moderator.
    */
    'blocked_patterns' => [
        'spell\s*caster',
        'love\s*spell',
        'money\s*ritual',
        'hack(?:er)?s?\s+for\s+hire',
        'recover\s+(?:your\s+)?(?:lost|stolen)\s+(?:crypto|bitcoin|funds)',
        'binary\s+options?\s+(?:recovery|expert|manager)',
        'whats\s*app\s+(?:me|him|her|dr)\b',
        '\bviagra\b',
        '\bcialis\b',
    ],
    'review_patterns' => [
        '\bcasino\b',
        '\bbetting\s+tips?\b',
        '\bloan\s+offer\b',
        '\binvest(?:ment)?\s+(?:plan|platform|opportunity)\b',
        '\bforex\s+(?:signals?|trading\s+account)\b',
        '\bclick\s+here\b',
        '\bdm\s+me\b',
    ],

    // Optional Cloudflare Turnstile check (external service). OFF by default: switching it on sends a token
    // and the reader's network address to Cloudflare, so it needs the owner's approval and a privacy-notice
    // update first. Keys come from the Cloudflare dashboard.
    'turnstile' => [
        'enabled' => (bool) env('COMMENTS_TURNSTILE', false),
        'site_key' => env('TURNSTILE_SITE_KEY'),
        'secret_key' => env('TURNSTILE_SECRET_KEY'),
    ],
];
