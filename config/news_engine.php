<?php

/*
 * The news engine (a separate program) and the key for its door. Empty = not connected: the admin page says so and
 * nothing else changes. The address must be reachable from this server only, never from the internet.
 *
 * Football may run as a second engine beside it, with its own door, key and story numbers (`football`). Empty = there is no
 * second engine and the site shows nothing of it. App\Services\NewsEngine\NewsEngine reads both.
 */

return [
    'url' => rtrim((string) env('NEWS_ENGINE_URL', ''), '/'),
    'key' => (string) env('NEWS_ENGINE_KEY', ''),
    // The name of the key (php artisan newsroom:token) with which the engine hands in its packages. Only that key may use
    // the owner's yes to a story (TransferProof); empty = nobody.
    'token' => (string) env('NEWS_ENGINE_TOKEN_NAME', ''),
    // The football engine (Transfer Mirror). `token_prefix` is how the names of all its keys begin, for example "football-":
    // it has three (hand in, verify, publish), and new ones every 90 days. From then on each engine works only in its own
    // field and is counted and paused by itself (App\Services\NewsEngine\NewsEngine::apart).
    'football' => [
        'url' => rtrim((string) env('NEWS_ENGINE_FOOTBALL_URL', ''), '/'),
        'key' => (string) env('NEWS_ENGINE_FOOTBALL_KEY', ''),
        'token_prefix' => (string) env('NEWS_ENGINE_FOOTBALL_TOKEN_PREFIX', ''),
    ],
    'timeout' => (int) env('NEWS_ENGINE_TIMEOUT', 6),
];
