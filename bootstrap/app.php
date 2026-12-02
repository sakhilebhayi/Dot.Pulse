<?php

use App\Http\Controllers\HealthStatusController;
use App\Http\Middleware\EnsureCompanyEntitled;
use App\Http\Middleware\EnsureOnboarded;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // EA-6 O-05: heartbeat ages and the failed-job count for the fleet watchdog. Outside the web group, so it starts
        // no session and sets no cookie; it reveals numbers only.
        then: function (): void {
            Route::get('/health/status', HealthStatusController::class)->middleware('throttle:60,1')->name('health.status');
        },
    )
    // R-50: the broadcasting auth route carries the entitlement check (the same routes as withRouting(channels:)).
    ->withBroadcasting(__DIR__.'/../routes/channels.php', ['middleware' => ['web', EnsureCompanyEntitled::class]])
    ->withMiddleware(function (Middleware $middleware): void {
        // Security headers and the nonce CSP on every response, including errors and the media route.
        $middleware->append(SecurityHeaders::class);

        // EA-8 (S-2): generated URLs (a password-reset or sign-in link, an asset URL) follow the Host header unless the host is
        // pinned, which let a forged Host poison them. The site answers only for APP_URL's host plus any in TRUSTED_HOSTS
        // (comma separated, for a second name such as www). Not enforced locally or under test (Laravel's own rule).
        if (env('APP_ENV') !== 'testing') {
            $middleware->trustHosts(at: function (): array {
                // Read at request time through config(): env() answers nothing once the configuration is cached on the host.
                $hosts = array_values(array_unique(array_filter([
                    (string) parse_url((string) config('app.url'), PHP_URL_HOST),
                    ...array_map('trim', explode(',', (string) config('app.trusted_hosts'))),
                ])));

                return $hosts === [] ? ['localhost'] : $hosts;
            }, subdomains: false);
        }

        // Aliases live here, not in routes/web.php: production runs with cached routes (`route:cache`), and a cached
        // route file is never loaded, so an alias defined there is missing and every page behind it answers 500.
        $middleware->alias([
            'pulse.onboarded' => EnsureOnboarded::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();
