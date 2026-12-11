<?php

namespace App\Services\Newsroom;

/**
 * Image licences the automated newsroom may use (gate G5): CC0, public domain, CC BY and CC BY-SA in any version.
 * Anything non-commercial (NC), no-derivatives (ND), unknown or empty is refused.
 */
final class LicencePolicy
{
    public static function accepts(?string $licence): bool
    {
        $licence = trim(preg_replace('/\s+/u', ' ', (string) $licence) ?? '');
        if ($licence === '' || preg_match((string) config('newsroom_api.media.refused_licence_pattern'), $licence) === 1) {
            return false;
        }
        foreach ((array) config('newsroom_api.media.licence_patterns') as $pattern) {
            if (preg_match((string) $pattern, $licence) === 1) {
                return true;
            }
        }

        return false;
    }
}
