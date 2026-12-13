<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies as Middleware;
use Illuminate\Http\Request;

/**
 * Reads trusted proxies from configuration at request time so the setting
 * still works when configuration is cached (env() is unavailable then).
 */
class TrustProxies extends Middleware
{
    /**
     * Only the client address, host, port and scheme are taken from the proxy. X-Forwarded-Prefix and the AWS ELB
     * header are not: the site is served from the root, and a prefix sent by anyone the proxy lets through would change
     * every generated URL on a page that the page cache (CacheAnonymousPages) then hands to every reader.
     */
    protected function headers()
    {
        return Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST
            | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO;
    }

    protected function proxies()
    {
        $configured = config('site.trusted_proxies');

        if ($configured === null || $configured === '') {
            return null;
        }

        return $configured === '*' ? '*' : array_values(array_filter(array_map('trim', explode(',', (string) $configured))));
    }
}
