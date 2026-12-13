<?php

use App\Http\Middleware\CacheAnonymousPages;
use App\Http\Middleware\EditorialAccess;
use App\Http\Middleware\EnsureMfaVerified;
use App\Http\Middleware\EnsureSessionIsCurrent;
use App\Http\Middleware\ResolveRedirects;
use App\Http\Middleware\ResponseHeaders;
use App\Http\Middleware\TrustProxies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->redirectUsersTo(fn () => route('admin.dashboard'));

        // Security headers are global so error responses (404, 419, 500 ...) carry them too.
        $middleware->prepend(ResponseHeaders::class);
        // Consulted only when a request would end in 404 (managed redirects and 410s).
        $middleware->append(ResolveRedirects::class);
        $middleware->replace(\Illuminate\Http\Middleware\TrustProxies::class, TrustProxies::class);

        // Host header allow-list (APP_URL host, or TRUSTED_HOSTS). Not applied in local/testing.
        $middleware->trustHosts(at: fn () => config('site.trusted_hosts'), subdomains: false);

        $middleware->web(append: [
            EnsureSessionIsCurrent::class,
        ]);

        $middleware->alias([
            'editorial' => EditorialAccess::class,
            'mfa' => EnsureMfaVerified::class,
            'page-cache' => CacheAnonymousPages::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReportDuplicates();
    })
    ->create();
