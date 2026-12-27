<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Global security and indexing headers. Registered as global middleware so
 * that rendered exceptions (404, 410, 419, 429, 500) carry the same policy.
 */
class ResponseHeaders
{
    private const PRIVATE_PATHS = ['admin', 'admin/*', 'login', 'login/*', 'reader', 'reader/*', 'invitations/*', 'newsletter/*', 'preview/*',
        'cart', 'cart/*', 'shop/order/*', 'shop/pay/*', 'shop/paid/*', 'shop/practice/*', 'shop/download/*', 'shop/file/*', 'shop/reminder/*', 'shop/back-in-stock/*', 'shop/withdraw', 'shop/withdraw/*', 'shop/ticket', 'shop/ticket/*', 'shop/*/design', 'studio/*', 'wholesale', 'wholesale/*',
        'storytellers/tell-us-your-story'];

    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);
        $headers = $response->headers;

        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('X-Frame-Options', 'DENY');
        $headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=(), interest-cohort=()');
        $headers->set('Cross-Origin-Opener-Policy', 'same-origin');

        // Optional Cloudflare Turnstile on the comment form (config comments.turnstile, OFF by default).
        $turnstile = config('comments.turnstile.enabled') ? ' https://challenges.cloudflare.com' : '';

        $csp = [
            "default-src 'self'",
            "script-src 'self'".$turnstile,
            "style-src 'self'",
            "img-src 'self' data:",
            // Podcast audio is served from this site only (public disk, see App\Models\PodcastAudio).
            "media-src 'self'",
            "font-src 'self'",
            "connect-src 'self'",
            // Only the privacy-enhanced YouTube player and TikTok's official player, each inserted after the reader
            // presses Play (App\Support\YouTube, App\Support\TikTok).
            "frame-src https://www.youtube-nocookie.com https://www.tiktok.com".$turnstile,
            "object-src 'none'",
            "frame-ancestors 'none'",
            "base-uri 'self'",
            "form-action 'self'",
        ];
        if ($request->isSecure()) {
            $csp[] = 'upgrade-insecure-requests';
        }
        // The newsletter preview renders an email (inline styles, no scripts at all), and the section card is an SVG
        // with one inline style (light and dark): their controllers set a stricter policy of their own, which is kept
        // for those routes only.
        if (! ($request->routeIs('admin.newsletter.preview', 'brand-card') && $headers->has('Content-Security-Policy'))) {
            $headers->set('Content-Security-Policy', implode('; ', $csp));
        }

        if ($request->isSecure() && config('site.hsts')) {
            $headers->set('Strict-Transport-Security', 'max-age='.(int) config('site.hsts_max_age').'; includeSubDomains');
        }

        $private = $request->is(...self::PRIVATE_PATHS);

        if ($private || $request->is('search') || ! config('site.indexable') || $response->getStatusCode() >= 400) {
            $headers->set('X-Robots-Tag', 'noindex, nofollow');
        }

        if ($private) {
            $headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }
}
