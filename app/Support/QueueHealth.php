<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Failed\CountableFailedJobProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Throwable;

/**
 * EA-3 (E-05): failed queued work (mostly email) must not disappear silently.
 *
 * - listen(): every job that finally fails is written to the log as one line with ids only (job name, uuid,
 *   connection, queue, exception class). Never the payload: it can hold an address, a code or someone's words.
 * - failedCount() / failedSince(): how many jobs sit in failed_jobs, for the health check. EA-6 wires summary() into
 *   /up; nothing here touches routes or the health provider.
 */
final class QueueHealth
{
    public static function listen(): void
    {
        Queue::failing(static function (JobFailed $event): void {
            try {
                Log::error('queue.job_failed', [
                    'job' => $event->job->resolveName(),
                    'uuid' => $event->job->uuid(),
                    'connection' => $event->connectionName,
                    'queue' => $event->job->getQueue(),
                    'attempts' => $event->job->attempts(),
                    'exception' => $event->exception::class,
                ]);
            } catch (Throwable) {
                // Logging must never turn a failed job into a crashed worker.
            }
        });
    }

    /** Jobs in failed_jobs, or null when that cannot be read (no table, no database). */
    public static function failedCount(): ?int
    {
        try {
            $failer = app('queue.failer');

            if ($failer instanceof CountableFailedJobProvider) {
                return (int) $failer->count();
            }

            return self::table()?->count();
        } catch (Throwable) {
            return null;
        }
    }

    /** Jobs that failed in the last $hours hours, or null when that cannot be read. */
    public static function failedSince(int $hours = 24): ?int
    {
        try {
            return self::table()?->where('failed_at', '>=', now()->subHours(max(1, $hours)))->count();
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array{failed_jobs: int|null, failed_last_24h: int|null} */
    public static function summary(): array
    {
        return ['failed_jobs' => self::failedCount(), 'failed_last_24h' => self::failedSince(24)];
    }

    private static function table(): ?Builder
    {
        $table = (string) config('queue.failed.table', 'failed_jobs');

        if (! in_array((string) config('queue.failed.driver'), ['database', 'database-uuids'], true) || $table === '') {
            return null;
        }

        return DB::connection(config('queue.failed.database'))->table($table);
    }
}
