<?php

use App\Http\Middleware\CacheAnonymousPages;
use App\Http\Middleware\EditorialAccess;
use App\Http\Middleware\EnsureMfaVerified;
use App\Http\Middleware\EnsureReaderIsCurrent;
use App\Http\Middleware\EnsureSessionIsCurrent;
use App\Http\Middleware\RedirectFrontControllerPaths;
use App\Http\Middleware\RedirectTrailingSlash;
use App\Http\Middleware\ResolveRedirects;
use App\Http\Middleware\ResponseHeaders;
use App\Http\Middleware\TrustProxies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\View;
use Symfony\Component\ErrorHandler\Error\FatalError;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->redirectUsersTo(fn (\Illuminate\Http\Request $request) => \App\Http\Controllers\Auth\LoginController::homeFor($request->user()));

        // Before routing: "/news/x/" is redirected (301) to "/news/x", so every page has one address (SEO programme,
        // Phase 2). Prepended first, so it runs after the /index.php redirect below.
        $middleware->prepend(RedirectTrailingSlash::class);
        // Before routing: /index.php/... is redirected (301) to the same address without /index.php,
        // so no link built with an /index.php base URL can reach a page, feed or the content cache.
        $middleware->prepend(RedirectFrontControllerPaths::class);
        // Security headers are global so error responses (404, 419, 500 ...) carry them too.
        // Prepended last, so it is the outermost middleware and the redirect above carries them as well.
        $middleware->prepend(ResponseHeaders::class);
        // Consulted only when a request would end in 404 (managed redirects and 410s).
        $middleware->append(ResolveRedirects::class);
        $middleware->replace(\Illuminate\Http\Middleware\TrustProxies::class, TrustProxies::class);

        // Host header allow-list (APP_URL host, or TRUSTED_HOSTS). Not applied in local/testing.
        $middleware->trustHosts(at: fn () => config('site.trusted_hosts'), subdomains: false);

        $middleware->web(append: [
            EnsureSessionIsCurrent::class,
            EnsureReaderIsCurrent::class,
        ]);

        $middleware->alias([
            'editorial' => EditorialAccess::class,
            'advertiser' => \App\Http\Middleware\AdvertiserAccess::class,
            'mfa' => EnsureMfaVerified::class,
            'page-cache' => CacheAnonymousPages::class,
            'throttle' => \App\Http\Middleware\ThrottlePages::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReportDuplicates();
        // PHP stopped a page halfway (time or memory). What was made of it goes away first; else it is sent before the error page, and the error page shows its contents a second time.
        $exceptions->render(function (FatalError $e): null {
            while (ob_get_level() > 0 && ob_end_clean()) {
                // each open piece of the page
            }
            View::flushState();

            return null; // the usual error page follows
        });
    })
    ->create();
