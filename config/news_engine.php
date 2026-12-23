<?php

/*
 * The news engine (a separate program) and the key for its door. Empty = not connected: the admin page says so and
 * nothing else changes. The address must be reachable from this server only, never from the internet.
 */

return [
    'url' => rtrim((string) env('NEWS_ENGINE_URL', ''), '/'),
    'key' => (string) env('NEWS_ENGINE_KEY', ''),
    'timeout' => (int) env('NEWS_ENGINE_TIMEOUT', 6),
];
