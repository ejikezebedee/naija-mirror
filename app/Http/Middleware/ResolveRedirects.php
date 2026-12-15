<?php

namespace App\Http\Middleware;

use App\Models\Redirect;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Global middleware: only when a GET/HEAD request would otherwise end in 404 does it
 * consult the redirect table, so normal traffic pays no extra query.
 */
class ResolveRedirects
{
    /**
     * Request attribute for the site's own read-only checks (App\Services\Seo\SiteChecker): such a request gets the same
     * answer, but no hit is counted, so the numbers staff see on the Redirects page are real visits only.
     */
    public const UNCOUNTED = 'redirects.uncounted';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($response->getStatusCode() !== 404 || ! $request->isMethodSafe() || $request->is('admin', 'admin/*')) {
            return $response;
        }

        try {
            $redirect = Redirect::query()->where('source_path', Redirect::normalise($request->getPathInfo()))->first();
        } catch (Throwable $e) {
            report($e);

            return $response;
        }

        if ($redirect === null) {
            return $response;
        }

        if ($request->attributes->get(self::UNCOUNTED) !== true) {
            Redirect::query()->whereKey($redirect->id)->update(['hits' => $redirect->hits + 1, 'last_hit_at' => now()]);
        }

        if ($redirect->status_code === 410) {
            return response()->view('errors.410', [], 410);
        }

        $target = str_starts_with((string) $redirect->target, '/') ? url($redirect->target) : (string) $redirect->target;

        return redirect()->to($target, $redirect->status_code);
    }
}
