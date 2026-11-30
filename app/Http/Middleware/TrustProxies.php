<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies as Middleware;

/**
 * Reads trusted proxies from configuration at request time so the setting
 * still works when configuration is cached (env() is unavailable then).
 */
class TrustProxies extends Middleware
{
    protected function proxies()
    {
        $configured = config('site.trusted_proxies');

        if ($configured === null || $configured === '') {
            return null;
        }

        return $configured === '*' ? '*' : array_values(array_filter(array_map('trim', explode(',', (string) $configured))));
    }
}
