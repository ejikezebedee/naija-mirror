<?php

namespace App\Services\Analytics;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * A short, unlinkable code for "this browser today": HMAC of IP and browser with a random salt that lives only in
 * the cache and expires after two days. Used to count a reader once a day and for advert frequency caps.
 * Nothing that identifies a person is stored, and codes from different days cannot be linked.
 */
final class VisitorId
{
    public static function for(Request $request, ?string $day = null): string
    {
        $day ??= now()->toDateString();
        // Always read from the cache (no copy kept in memory), so every process uses the same secret of the day.
        Cache::add('analytics:salt:'.$day, bin2hex(random_bytes(32)), now()->addDays(2));
        $salt = (string) Cache::get('analytics:salt:'.$day);

        return substr(hash_hmac('sha256', $request->ip().'|'.mb_substr((string) $request->userAgent(), 0, 500), $salt), 0, 40);
    }

    /**
     * The same kind of code for the network address alone (the browser name is easy to change, the address is not).
     * Used to limit advert clicks and impressions that are billed.
     */
    public static function forAddress(Request $request, ?string $day = null): string
    {
        $day ??= now()->toDateString();
        Cache::add('analytics:salt:'.$day, bin2hex(random_bytes(32)), now()->addDays(2));

        return substr(hash_hmac('sha256', 'ip|'.self::network((string) $request->ip()), (string) Cache::get('analytics:salt:'.$day)), 0, 40);
    }

    /** An IPv6 address counts as its /64 network (one home or phone gets a whole /64); IPv4 as itself. */
    public static function network(string $ip): string
    {
        $packed = str_contains($ip, ':') ? @inet_pton($ip) : false;

        return $packed !== false ? bin2hex(substr($packed, 0, 8)).'::/64' : $ip;
    }
}
