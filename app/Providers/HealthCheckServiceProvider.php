<?php

namespace App\Providers;

use App\Support\OpsHeartbeat;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * /up answered 200 whenever PHP booted, even with the database down. The framework dispatches DiagnosingHealth before it
 * renders the page: a failing query here turns the answer into a 500 (the exception text is never shown).
 *
 * EA-6 O-05: the scheduler and queue heartbeats read by /health/status (App\Support\OpsHeartbeat). The scheduled event
 * is registered here rather than in routes/console.php so it sits next to the endpoint that reads it; its name carries
 * "heartbeat", which config('dot_cron.always') keeps running in essential-only mode.
 */
class HealthCheckServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Event::listen(DiagnosingHealth::class, fn () => DB::select('select 1'));

        Event::listen(Looping::class, fn () => OpsHeartbeat::beatQueue());

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->call(fn () => OpsHeartbeat::beatScheduler())
                ->name('pulse:heartbeat')
                ->everyMinute();
        });
    }
}
