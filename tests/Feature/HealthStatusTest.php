<?php

namespace Tests\Feature;

use App\Support\EssentialCron;
use App\Support\OpsHeartbeat;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** EA-6 O-05: the scheduler and queue heartbeats and /health/status. */
class HealthStatusTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        OpsHeartbeat::resetQueueThrottle();
    }

    public function test_status_is_degraded_before_any_heartbeat(): void
    {
        $response = $this->getJson('/health/status');

        $response->assertStatus(503)
            ->assertJson([
                'status' => 'degraded',
                'checks' => ['scheduler' => 'never', 'queue' => 'never', 'failed_jobs' => 'ok'],
                'scheduler_heartbeat_age_seconds' => null,
                'queue_heartbeat_age_seconds' => null,
                'failed_jobs' => 0,
            ]);
    }

    public function test_status_is_ok_with_fresh_heartbeats_and_reports_failed_jobs(): void
    {
        OpsHeartbeat::beatScheduler();
        OpsHeartbeat::beatQueue();
        DB::table('failed_jobs')->insert([
            'uuid' => 'a1b2c3', 'connection' => 'database', 'queue' => 'default',
            'payload' => '{"secret":"never shown"}', 'exception' => 'RuntimeException: /home/someone/app', 'failed_at' => now(),
        ]);

        $response = $this->getJson('/health/status');

        $response->assertOk()
            ->assertJson(['status' => 'ok', 'checks' => ['scheduler' => 'ok', 'queue' => 'ok', 'failed_jobs' => 'attention'], 'failed_jobs' => 1]);
        $this->assertLessThanOrEqual(5, $response->json('scheduler_heartbeat_age_seconds'));
        $this->assertSame(['status', 'checks', 'scheduler_heartbeat_age_seconds', 'queue_heartbeat_age_seconds', 'failed_jobs', 'failed_jobs_last_24h'], array_keys($response->json()));
        $this->assertStringNotContainsString('never shown', $response->getContent());
        $this->assertStringNotContainsString('/home/', $response->getContent());
        $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));
        $response->assertCookieMissing(config('session.cookie'));
    }

    public function test_a_stale_scheduler_heartbeat_degrades_the_status(): void
    {
        Cache::forever(OpsHeartbeat::SCHEDULER_KEY, time() - OpsHeartbeat::SCHEDULER_STALE_AFTER - 60);
        OpsHeartbeat::beatQueue();

        $this->getJson('/health/status')
            ->assertStatus(503)
            ->assertJson(['status' => 'degraded', 'checks' => ['scheduler' => 'stale', 'queue' => 'ok']]);
    }

    public function test_the_queue_worker_loop_writes_the_queue_heartbeat_at_most_every_thirty_seconds(): void
    {
        event(new Looping('database', 'default'));
        $first = Cache::get(OpsHeartbeat::QUEUE_KEY);
        $this->assertIsInt($first);

        Cache::forget(OpsHeartbeat::QUEUE_KEY);
        event(new Looping('database', 'default'));
        $this->assertNull(Cache::get(OpsHeartbeat::QUEUE_KEY), 'a second loop within 30 s must not write the cache again');
    }

    public function test_the_scheduler_heartbeat_is_scheduled_every_minute_and_survives_essential_only_mode(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => $e instanceof CallbackEvent && $e->description === 'pulse:heartbeat');

        $this->assertNotNull($event, 'the pulse:heartbeat scheduled event is missing');
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue(EssentialCron::isEssential($event));

        config(['dot_cron.essential_only' => true]);
        EssentialCron::apply(app(Schedule::class));
        $this->assertTrue($event->filtersPass($this->app));

        $event->run($this->app);
        $this->assertIsInt(Cache::get(OpsHeartbeat::SCHEDULER_KEY));
    }
}
