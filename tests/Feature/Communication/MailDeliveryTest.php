<?php

namespace Tests\Feature\Communication;

use App\Notifications\PulseNotice;
use App\Services\Pulse\Lines\NotificationPrefs;
use App\Services\Pulse\Lines\Notifier;
use App\Support\QueueHealth;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\LinesFixtures;
use Tests\TestCase;

/** EA-3: E-10 (quiet hours defer, not drop), E-05 (retries, backoff, failed-job visibility). */
class MailDeliveryTest extends TestCase
{
    use LinesFixtures;
    use RefreshDatabase;

    private function quietPerson()
    {
        $u = $this->person();
        app(NotificationPrefs::class)->update($u, ['timezone' => 'Africa/Johannesburg', 'quiet_start' => '22:00', 'quiet_end' => '06:00']);

        return $u;
    }

    // -- E-10 ------------------------------------------------------------------------------------------------------

    public function test_quiet_hours_hold_the_email_until_they_end(): void
    {
        config(['queue.default' => 'database']);
        Notification::fake();
        $u = $this->quietPerson();
        $this->travelTo(now('UTC')->setDate(2026, 11, 10)->setTime(21, 0)); // 23:00 in Johannesburg

        app(Notifier::class)->notify($u, 'lines', ['type' => 'line_reply', 'title' => 'A reply']);

        $mail = Notification::sent($u, PulseNotice::class)->first(fn ($n) => $n->channels === ['mail']);
        $this->assertNotNull($mail, 'the email is not dropped');
        $this->assertSame('2026-11-11 04:00:00', $mail->delay->utc()->format('Y-m-d H:i:s'), '06:00 in Johannesburg');
        $this->assertNotNull($mail->unlessReadId);
        $inApp = Notification::sent($u, PulseNotice::class)->first(fn ($n) => $n->channels === ['database']);
        $this->assertSame($inApp->id, $mail->unlessReadId, 'it is tied to its in-app copy');
    }

    public function test_quiet_hours_seen_from_after_midnight_end_the_same_morning(): void
    {
        $u = $this->quietPerson();
        $this->travelTo(now('UTC')->setDate(2026, 11, 10)->setTime(1, 0)); // 03:00 in Johannesburg

        $this->assertSame('2026-11-10 04:00:00', app(NotificationPrefs::class)->quietUntil($u)->format('Y-m-d H:i:s'));

        $this->travelTo(now('UTC')->setDate(2026, 11, 10)->setTime(8, 0)); // 10:00: not quiet
        $this->assertNull(app(NotificationPrefs::class)->quietUntil($u));
    }

    public function test_a_held_email_is_not_sent_once_the_in_app_copy_was_read(): void
    {
        $u = $this->person();
        $u->notifyNow($inApp = tap(new PulseNotice(['title' => 'A reply', 'category' => 'lines'], ['database']), fn ($n) => $n->id = (string) Str::uuid()));
        $held = new PulseNotice(['title' => 'A reply'], ['mail']);
        $held->unlessReadId = $inApp->id;

        $this->assertTrue($held->shouldSend($u, 'mail'));
        $u->notifications()->first()->markAsRead();
        $this->assertFalse($held->shouldSend($u, 'mail'));
        $this->assertTrue((new PulseNotice(['title' => 'x'], ['mail']))->shouldSend($u, 'mail'), 'an email that was never held always goes');
    }

    public function test_a_queue_that_cannot_hold_jobs_still_leaves_the_email_out_in_quiet_hours(): void
    {
        config(['queue.default' => 'sync']);
        Notification::fake();
        $u = $this->quietPerson();
        $this->travelTo(now('UTC')->setDate(2026, 11, 10)->setTime(21, 0));

        app(Notifier::class)->notify($u, 'lines', ['type' => 'line_reply', 'title' => 'A reply']);

        $this->assertSame([['database']], Notification::sent($u, PulseNotice::class)->map(fn ($n) => $n->channels)->values()->all());
    }

    // -- E-05 ------------------------------------------------------------------------------------------------------

    public function test_the_notice_email_is_retried_with_backoff(): void
    {
        $notice = new PulseNotice(['title' => 'x'], ['mail']);

        $this->assertSame(4, $notice->tries);
        $this->assertSame([60, 300, 900], $notice->backoff());
    }

    public function test_a_failed_job_is_logged_with_ids_only(): void
    {
        Log::spy();
        $job = $this->createMock(Job::class);
        $job->method('resolveName')->willReturn('Illuminate\Notifications\SendQueuedNotifications');
        $job->method('uuid')->willReturn('9b1c-uuid');
        $job->method('getQueue')->willReturn('default');
        $job->method('attempts')->willReturn(4);
        $job->expects($this->never())->method('getRawBody');

        event(new JobFailed('database', $job, new RuntimeException('SMTP said no to someone@example.com')));

        Log::shouldHaveReceived('error')->withArgs(function (string $message, array $context) {
            return $message === 'queue.job_failed'
                && $context === [
                    'job' => 'Illuminate\Notifications\SendQueuedNotifications', 'uuid' => '9b1c-uuid', 'connection' => 'database',
                    'queue' => 'default', 'attempts' => 4, 'exception' => RuntimeException::class,
                ];
        })->once();
    }

    public function test_the_failed_jobs_count_is_readable_for_the_health_check(): void
    {
        $this->assertSame(['failed_jobs' => 0, 'failed_last_24h' => 0], QueueHealth::summary());

        DB::table('failed_jobs')->insert([
            ['uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()->subHours(2)],
            ['uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()->subDays(3)],
        ]);

        $this->assertSame(2, QueueHealth::failedCount());
        $this->assertSame(1, QueueHealth::failedSince(24));
    }

    public function test_the_count_is_null_not_an_error_when_it_cannot_be_read(): void
    {
        config(['queue.failed.table' => 'no_such_table']);
        $this->app->forgetInstance('queue.failer');

        $this->assertNull(QueueHealth::failedCount());
        $this->assertNull(QueueHealth::failedSince());
    }
}
