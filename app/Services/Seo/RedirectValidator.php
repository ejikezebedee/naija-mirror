<?php

namespace App\Services\Seo;

use App\Models\Redirect;
use Illuminate\Validation\ValidationException;

/**
 * Validates managed redirects: no redirects away from the newsroom or system paths,
 * only http(s) targets, and no chains that loop back (cycle detection over existing rules).
 */
class RedirectValidator
{
    private const PROTECTED_PREFIXES = ['/admin', '/login', '/logout', '/invitations', '/up', '/storage', '/assets'];

    private const MAX_HOPS = 10;

    /** @return array{source_path: string, target: ?string} */
    public function validate(string $source, ?string $target, int $status, bool $allowExternal = false): array
    {
        $sourcePath = Redirect::normalise($source);

        foreach (self::PROTECTED_PREFIXES as $prefix) {
            if ($sourcePath === $prefix || str_starts_with($sourcePath, $prefix.'/')) {
                throw ValidationException::withMessages(['source_path' => 'System paths cannot be redirected.']);
            }
        }
        if ($sourcePath === '/') {
            throw ValidationException::withMessages(['source_path' => 'The homepage cannot be redirected.']);
        }

        if ($status === 410) {
            return ['source_path' => $sourcePath, 'target' => null];
        }

        $target = trim((string) $target);
        if (str_starts_with($target, '/') && ! str_starts_with($target, '//')) {
            $targetPath = Redirect::normalise($target);
            $storedTarget = $targetPath.(parse_url($target, PHP_URL_QUERY) ? '?'.parse_url($target, PHP_URL_QUERY) : '');
        } elseif (filter_var($target, FILTER_VALIDATE_URL) && in_array(parse_url($target, PHP_URL_SCHEME), ['https', 'http'], true)) {
            $storedTarget = $target;
            $ownHost = parse_url((string) config('app.url'), PHP_URL_HOST);
            $targetHost = mb_strtolower((string) parse_url($target, PHP_URL_HOST));
            $targetPath = $targetHost === $ownHost ? Redirect::normalise($target) : null;
            // Off-site redirects from our domain could be abused for phishing: owner or allow-listed hosts only.
            if ($targetPath === null && ! $allowExternal && ! in_array($targetHost, config('site.redirect_external_hosts', []), true)) {
                throw ValidationException::withMessages(['target' => 'Redirects to other websites need an owner, or the host must be on the allow-list (REDIRECT_EXTERNAL_HOSTS).']);
            }
        } else {
            throw ValidationException::withMessages(['target' => 'Use a path starting with / or a full https:// address.']);
        }

        if ($targetPath !== null && $this->leadsBackTo($sourcePath, $targetPath)) {
            throw ValidationException::withMessages(['target' => 'This redirect would create a loop.']);
        }

        return ['source_path' => $sourcePath, 'target' => $storedTarget];
    }

    private function leadsBackTo(string $source, string $targetPath): bool
    {
        $seen = [];
        $current = $targetPath;
        for ($hop = 0; $hop < self::MAX_HOPS; $hop++) {
            if ($current === $source || isset($seen[$current])) {
                return true;
            }
            $seen[$current] = true;
            $next = Redirect::query()->where('source_path', $current)->value('target');
            if ($next === null || ! str_starts_with($next, '/')) {
                return false;
            }
            $current = Redirect::normalise($next);
        }

        return true; // Too many hops: treat as a loop/chain that should be flattened.
    }
}
