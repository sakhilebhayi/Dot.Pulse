<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * EA-6 O-05: the scheduler and the cron-started queue worker each leave a timestamp in the cache, so /health/status
 * can tell a watchdog how long ago each last ran and how many jobs have failed. A dead worker used to show only as
 * posts stuck in "pending".
 *
 * The scheduler beat is a scheduled event named "pulse:heartbeat" (HealthCheckServiceProvider): "heartbeat" is in
 * config('dot_cron.always'), so it runs while the host is in essential-only mode. The queue beat is written from the
 * worker's Looping event, at most once every QUEUE_BEAT_EVERY seconds per process, so an idle worker still beats and
 * a busy one does not write the cache before every job.
 */
final class OpsHeartbeat
{
    public const SCHEDULER_KEY = 'pulse:heartbeat:scheduler';

    public const QUEUE_KEY = 'pulse:heartbeat:queue';

    /** The scheduler runs every minute: three missed minutes is stale. */
    public const SCHEDULER_STALE_AFTER = 180;

    /** The worker starts every second minute and runs up to 50 s: five minutes without a beat is stale. */
    public const QUEUE_STALE_AFTER = 300;

    public const QUEUE_BEAT_EVERY = 30;

    private static ?int $lastQueueBeat = null;

    public static function beatScheduler(): void
    {
        Cache::forever(self::SCHEDULER_KEY, time());
    }

    public static function beatQueue(): void
    {
        $now = time();
        if (self::$lastQueueBeat !== null && $now - self::$lastQueueBeat < self::QUEUE_BEAT_EVERY) {
            return;
        }

        try {
            Cache::forever(self::QUEUE_KEY, $now);
            self::$lastQueueBeat = $now;
        } catch (Throwable) {
            // A cache hiccup must never stop the worker from processing jobs.
        }
    }

    public static function resetQueueThrottle(): void
    {
        self::$lastQueueBeat = null;
    }

    /**
     * Numbers only: ages in seconds (null when never seen), the failed-job count (null when it cannot be read) and
     * the overall verdict. Nothing here names a host, a path, a job payload or an exception.
     *
     * @return array{status: string, checks: array<string, string>, scheduler_heartbeat_age_seconds: ?int, queue_heartbeat_age_seconds: ?int, failed_jobs: ?int, failed_jobs_last_24h: ?int}
     */
    public static function status(): array
    {
        $now = time();
        $schedulerAge = self::age(self::SCHEDULER_KEY, $now);
        $queueAge = self::age(self::QUEUE_KEY, $now);

        try {
            $failed = DB::table('failed_jobs')->count();
        } catch (Throwable) {
            $failed = null;
        }

        $checks = [
            'scheduler' => self::verdict($schedulerAge, self::SCHEDULER_STALE_AFTER),
            'queue' => self::verdict($queueAge, self::QUEUE_STALE_AFTER),
            'failed_jobs' => $failed === null ? 'unknown' : ($failed === 0 ? 'ok' : 'attention'),
        ];

        return [
            'status' => in_array($checks['scheduler'], ['stale', 'never'], true) || in_array($checks['queue'], ['stale', 'never'], true) || $failed === null
                ? 'degraded'
                : 'ok',
            'checks' => $checks,
            'scheduler_heartbeat_age_seconds' => $schedulerAge,
            'queue_heartbeat_age_seconds' => $queueAge,
            'failed_jobs' => $failed,
            // EA-3 E-05: recent failures, so a watchdog can tell a new problem from an old backlog.
            'failed_jobs_last_24h' => QueueHealth::failedSince(24),
        ];
    }

    private static function age(string $key, int $now): ?int
    {
        try {
            $at = Cache::get($key);
        } catch (Throwable) {
            return null;
        }

        return is_numeric($at) ? max(0, $now - (int) $at) : null;
    }

    private static function verdict(?int $age, int $staleAfter): string
    {
        if ($age === null) {
            return 'never';
        }

        return $age > $staleAfter ? 'stale' : 'ok';
    }
}
