<?php

namespace App\Providers;

use App\Enums\Role;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\View;
use App\Services\Comments\CommentGuard;
use App\Services\ContentCache;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ContentCache::class);
        $this->app->singleton(\App\Services\Analytics\GeoIp::class);
        $this->app->bind(\App\Services\Media\MalwareScanner::class, \App\Services\Media\ClamAvScanner::class);
    }

    public function boot(): void
    {
        Paginator::defaultView('partials.pagination');

        // One Gate ability per permission in the role matrix (App\Enums\Role::PERMISSIONS).
        foreach (array_keys(Role::PERMISSIONS) as $ability) {
            Gate::define($ability, fn (User $user) => $user->canAccess($ability));
        }

        // Behind a proxy, an unset or placeholder TRUSTED_PROXIES makes every visitor share one rate-limit bucket.
        if ($this->app->isProduction() && str_contains((string) config('site.trusted_proxies'), 'CHANGE_ME')) {
            \Illuminate\Support\Facades\Log::channel(config('logging.security_channel'))->critical('security.config.trusted_proxies_placeholder');
        }

        // When the regular work of the shop last ran. Only its own commands (App\Services\Shop\Rules\Tasks).
        \Illuminate\Support\Facades\Event::listen(fn (\Illuminate\Console\Events\CommandStarting $e) => \App\Services\Shop\Rules\Tasks::started($e->command));
        \Illuminate\Support\Facades\Event::listen(fn (\Illuminate\Console\Events\CommandFinished $e) => \App\Services\Shop\Rules\Tasks::finished($e->command, $e->exitCode));

        // Counts what goes to the log as an error (App\Services\Health\Faults).
        \Illuminate\Support\Facades\Event::listen(fn (\Illuminate\Log\Events\MessageLogged $e) => app(\App\Services\Health\Faults::class)->logged($e));

        View::share('assetVersion', (string) config('site.asset_version'));

        View::composer('layouts.public', function ($view) {
            // The header navigation in two rows (config/navigation.php, App\Support\Navigation).
            $view->with('navRows', \App\Support\Navigation::cached());
            $view->with('publisher', ['name' => Setting::get('publisher.legal_name')]);
            $view->with('consentRequired', filled(config('services.ga4_measurement_id')));
        });

        RateLimiter::for('public-forms', fn (Request $request) => [
            Limit::perMinute(5)->by('form:'.$request->ip()),
            Limit::perDay(50)->by('form-day:'.$request->ip()),
        ]);
        // Ordering and paying, each page for itself: for one buyer, and for the whole address, because many buyers share the
        // address of one mobile network.
        RateLimiter::for('buying', function (Request $request) {
            $page = (string) $request->route()?->getName();

            return [Limit::perMinute($page === 'shop.checkout' ? 15 : 30)->by($page.':'.$request->session()->getId()), Limit::perMinute($page === 'shop.checkout' ? 60 : 120)->by($page.':'.$request->ip())];
        });
        // Reader comments and reports: grouped by IPv6 /64 so that changing the low address bits does not help, and
        // generous because mobile carriers put many readers behind one address. CommentGuard does the fine limits.
        // Keyed by the same keyed code as the comments (CommentGuard::ipHash), never by the address itself, as the
        // privacy notice says.
        RateLimiter::for('comments', function (Request $request) {
            $code = app(CommentGuard::class)->ipHash($request->ip());

            return [Limit::perMinute(30)->by('comments:'.$code), Limit::perDay(600)->by('comments-day:'.$code)];
        });
        // Contact form: a few messages per hour from one address is plenty for a genuine reader.
        // Per account and not per address: many readers share one mobile network.
        RateLimiter::for('reader-account', fn (Request $request) => Limit::perMinute(30)->by('account:'.($request->session()->get('reader_hash') ?? $request->ip())));
        RateLimiter::for('contact', fn (Request $request) => [
            Limit::perMinute(3)->by('contact:'.$request->ip()),
            Limit::perHour(10)->by('contact-hour:'.$request->ip()),
        ]);
        // Reader analytics beacon: a busy reader sends a handful per page; anything faster is not a person.
        // Generous because many mobile readers share one carrier address; IPv6 is limited per /64 (one home or phone).
        $readerKey = function (Request $request): string {
            $ip = (string) $request->ip();
            $packed = str_contains($ip, ':') ? inet_pton($ip) : false;

            return $packed !== false ? bin2hex(substr($packed, 0, 8)) : $ip;
        };
        RateLimiter::for('analytics', fn (Request $request) => Limit::perMinute(300)->by('hit:'.$readerKey($request))
            ->response(fn () => response()->noContent()));
        // Short share links (/s/<code>): a reader follows one link at a time; the same allowance as the beacon keeps
        // readers behind one carrier address working, while stopping a script from walking every possible code.
        RateLimiter::for('short-links', fn (Request $request) => Limit::perMinute(300)->by('short:'.$readerKey($request)));
        // Public read-only API: 60 requests a minute per address.
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(60)->by('api:'.$request->ip()));
        RateLimiter::for('search', fn (Request $request) => Limit::perMinute(30)->by('search:'.$request->ip()));
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(10)->by('login:'.$request->ip()));
    }
}
