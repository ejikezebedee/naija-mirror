<?php

$appHost = parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST) ?: 'localhost';
$hosts = array_values(array_filter(array_map('trim', explode(',', (string) env('TRUSTED_HOSTS', $appHost)))));

return [
    'tagline' => env('SITE_TAGLINE', 'Independent journalism. Informed perspectives.'),

    // Indexing is deliberately off until the owner signs off a production launch.
    'indexable' => (bool) env('SITE_INDEXABLE', false),

    'description' => 'Independent reporting and informed perspectives on Nigeria, Africa and the world.',

    // The site's X (Twitter) account, e.g. "thenaijamirror" (with or without "@"), shown in link previews as
    // twitter:site. Empty until the owner names the account; nothing is emitted while it is empty.
    'twitter_handle' => env('SITE_TWITTER_HANDLE', ''),
    'language' => env('SITE_LANGUAGE', 'en'),

    // Exact host names, converted to anchored patterns for Symfony's trusted-host check.
    'trusted_hosts' => array_map(fn (string $host) => '^'.preg_quote(strtolower($host), '/').'$', $hosts),

    // Comma separated proxy IPs/CIDRs, or "*" only when the app is reachable exclusively through the proxy.
    'trusted_proxies' => env('TRUSTED_PROXIES'),

    // Send HSTS only once HTTPS has been verified end to end in the target environment.
    'hsts' => (bool) env('SITE_HSTS', false),
    // Server-side cache of public pages for readers who are not signed in (App\Http\Middleware\CacheAnonymousPages).
    // OFF unless PAGE_CACHE=true (the owner switches it on separately, after its regression checks). The TTL (at most
    // 60 s; larger values are clamped) bounds how long a scheduled story can take to appear (editorial and comment
    // changes show at once). Bounded storage (App\Support\PageCache): a store of its own if PAGE_CACHE_STORE names one
    // (default: the default cache store), copies over PAGE_CACHE_MAX_KB compressed are not kept, and each kind of page
    // has its own budget of copies stored a minute (defaults: at most about 64 MB in all).
    'page_cache' => (bool) env('PAGE_CACHE', false),
    'page_cache_ttl' => (int) env('PAGE_CACHE_TTL', 60),
    'page_cache_store' => env('PAGE_CACHE_STORE'),
    'page_cache_max_kb' => (int) env('PAGE_CACHE_MAX_KB', 64),
    'page_cache_max_stories_per_minute' => (int) env('PAGE_CACHE_MAX_STORIES_PER_MINUTE', 300),
    'page_cache_max_listings_per_minute' => (int) env('PAGE_CACHE_MAX_LISTINGS_PER_MINUTE', 100),
    'page_cache_max_front_per_minute' => (int) env('PAGE_CACHE_MAX_FRONT_PER_MINUTE', 100),
    'hsts_max_age' => (int) env('SITE_HSTS_MAX_AGE', 31536000),

    // Hosts SEO editors may redirect to (owners may redirect anywhere). Comma separated.
    'redirect_external_hosts' => array_values(array_filter(array_map(fn ($h) => mb_strtolower(trim($h)), explode(',', (string) env('REDIRECT_EXTERNAL_HOSTS', ''))))),

    // Staff IP addresses in the audit log are removed after this many days (0 = keep).
    'audit_ip_retention_days' => (int) env('AUDIT_IP_RETENTION_DAYS', 90),
    // Contact form retention (also stated in the privacy notice; change both together).
    'enquiry_retention_days' => 365,
    'enquiry_spam_retention_days' => 30,
    // Stories readers send for the Storytellers room (privacy notice): refused, never answered, and the sender's email address.
    'storytellers_refused_days' => 30,
    'storytellers_waiting_days' => 180,
    'storytellers_email_days' => 90,
    'storytellers_unpublished_days' => 180, // taken off the site, or its person hidden
    'storytellers_empty_days' => 30, // a person the office made, without any story
    'newsletter_pending_retention_days' => 30,
    'feed_description' => 'News, analysis and commentary on Nigeria, Africa and the wider world from The Naija Mirror.',

    'per_page' => 15,

    // How many hours an editor's front-page choice holds (App\Services\HomePage rule 5): the chosen lead, a featured
    // story and the pinned top and "Nigeria & South East" stories, counted from the later of the story's publication and
    // the choice. Then the automatic rules take over, so the newsroom's morning stories reach the top.
    // Existing newsroom only; disable automatic banners/lead without changing publication or manual choices.
    'auto_breaking_news' => (bool) env('AUTO_BREAKING_NEWS', true),
    'home_lead_max_hours' => max(1, (int) env('HOME_LEAD_MAX_HOURS', 24)),

    // Reader-facing dates are shown in West Africa Time; storage and the newsroom use UTC.
    'display_timezone' => env('SITE_DISPLAY_TIMEZONE', 'Africa/Lagos'),
    'display_timezone_label' => env('SITE_DISPLAY_TIMEZONE_LABEL', 'WAT'),

    // Cache-busting suffix for /assets files. Set to the release id on deploy.
    'asset_version' => env('ASSET_VERSION', '2026.12.15-reader-edition'),

    // Sitemap shard size (Google's per-file limit is 50,000 URLs / 50MB uncompressed).
    'sitemap_shard_size' => (int) env('SITEMAP_SHARD_SIZE', 10000),
    'news_sitemap_limit' => 1000,
    'news_sitemap_days' => 2,
];
