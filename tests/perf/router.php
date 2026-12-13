<?php

/**
 * LOCAL LAB ONLY: router for PHP's built-in server that serves static files the way production nginx does
 * (Cache-Control: public, max-age=31536000, immutable), so "warm" lab runs reflect a returning reader.
 * Usage: php -S 127.0.0.1:8030 -t public tests/perf/router.php
 */
$uri = urldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '/');
$file = realpath(__DIR__.'/../../public'.$uri);
$public = realpath(__DIR__.'/../../public');
$uploads = realpath(__DIR__.'/../../storage/app/public'); // public/storage is a link to it (php artisan storage:link)
$inside = $file !== false && (str_starts_with($file, $public) || ($uploads !== false && str_starts_with($file, $uploads)));
if ($uri !== '/' && $inside && is_file($file) && ! str_ends_with($file, '.php')) {
    $types = ['css' => 'text/css', 'js' => 'text/javascript', 'svg' => 'image/svg+xml', 'png' => 'image/png', 'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'avif' => 'image/avif', 'ico' => 'image/x-icon', 'webmanifest' => 'application/manifest+json',
        'woff2' => 'font/woff2', 'xml' => 'application/xml', 'txt' => 'text/plain'];
    header('Content-Type: '.($types[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? 'application/octet-stream'));
    header('Cache-Control: public, max-age=31536000, immutable');
    header('Content-Length: '.filesize($file));
    readfile($file);

    return true;
}
$_SERVER['SCRIPT_FILENAME'] = $public.DIRECTORY_SEPARATOR.'index.php';
require $public.'/index.php';
