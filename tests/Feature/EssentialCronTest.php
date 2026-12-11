<?php

namespace Tests\Feature;

use App\Support\EssentialCron;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

class EssentialCronTest extends TestCase
{
    /**
     * EA-3 (E-09): every scheduled command and whether it sends email or notifications. A new scheduled job fails
     * test_every_scheduled_job_is_classified until someone writes it here, and every job marked true must be on
     * dot_cron.essential, so a notifying job can never be paused by the owner's essential-cron order without a test
     * going red. (pulse:match sends nothing itself; the digest refreshes its own people's matches instead.)
     */
    private const SENDS = [
        'pulse:sweep-pending' => false,
        'pulse:publish-metrics' => false,
        'pulse:lines:sweep' => true,   // request expired (to the sender), quote expired (to both sides)
        'pulse:index' => false,
        'pulse:match' => false,
        'pulse:digest' => true,        // the digest email
        'pulse:expire' => true,        // hiring signal lapsed (to page owners and admins)
        'pulse:retention' => false,
        'pulse:report-activity' => true, // the company's InfoDot office: who is waiting on it
        'pulse:heartbeat' => false,    // EA-6 scheduler heartbeat; sends nothing, kept running by dot_cron.always
    ];

    /** The artisan command name of a scheduled event ("'/usr/bin/php' 'artisan' pulse:digest" gives pulse:digest). */
    private static function commandOf(Event $event): string
    {
        $label = (string) ($event->command ?? $event->description ?? '');

        return preg_match("/artisan'?\\s+'?([\\w:-]+)/", $label, $m) ? $m[1] : trim($label);
    }

    /** @return list<string> */
    private function scheduledCommands(): array
    {
        return collect(app(Schedule::class)->events())->map(fn (Event $e) => self::commandOf($e))->values()->all();
    }

    public function test_every_scheduled_job_is_classified(): void
    {
        $commands = $this->scheduledCommands();
        $this->assertNotEmpty($commands);

        foreach ($commands as $command) {
            $this->assertArrayHasKey($command, self::SENDS, "Scheduled job '{$command}' is not in EssentialCronTest::SENDS. Decide whether it sends email or notifications.");
        }

        foreach (array_keys(self::SENDS) as $command) {
            $this->assertContains($command, $commands, "EssentialCronTest::SENDS names '{$command}' but it is no longer scheduled.");
        }
    }

    public function test_every_job_that_sends_mail_or_notifications_is_essential(): void
    {
        config(['dot_cron.essential_only' => true]);
        $schedule = app(Schedule::class);
        EssentialCron::apply($schedule);

        foreach ($schedule->events() as $event) {
            $command = self::commandOf($event);

            if (self::SENDS[$command] ?? false) {
                $this->assertTrue(EssentialCron::isEssential($event), "'{$command}' sends email or notifications and must be in dot_cron.essential.");
                $this->assertTrue($event->filtersPass($this->app), "'{$command}' must run while essential_only is on.");
            }
        }
    }

    public function test_the_paused_jobs_are_exactly_the_ones_that_send_nothing(): void
    {
        config(['dot_cron.essential_only' => true]);
        $schedule = app(Schedule::class);
        EssentialCron::apply($schedule);

        $paused = collect($schedule->events())->reject(fn ($e) => EssentialCron::isEssential($e))
            ->map(fn (Event $e) => self::commandOf($e))
            ->sort()->values()->all();

        $this->assertSame(['pulse:index', 'pulse:match', 'pulse:publish-metrics', 'pulse:retention', 'pulse:sweep-pending'], $paused);
    }

    public function test_every_named_email_job_is_still_scheduled(): void
    {
        $labels = collect(app(Schedule::class)->events())
            ->map(fn ($event) => strtolower(($event->command ?? '').' '.($event->description ?? '')));

        $this->assertIsArray(config('dot_cron.essential'));

        foreach ((array) config('dot_cron.essential') as $needle) {
            $this->assertTrue(
                $labels->contains(fn (string $label): bool => str_contains($label, strtolower((string) $needle))),
                "dot_cron.essential names '{$needle}' but no scheduled job matches it."
            );
        }
    }

    public function test_non_email_jobs_are_skipped_while_essential_only_is_on(): void
    {
        config(['dot_cron.essential_only' => true]);
        $schedule = app(Schedule::class);
        EssentialCron::apply($schedule);

        foreach ($schedule->events() as $event) {
            if (! EssentialCron::isEssential($event)) {
                $this->assertFalse($event->filtersPass($this->app), ($event->description ?: $event->command).' must be paused.');
            }
        }

        $this->assertNotEmpty(EssentialCron::needles());
    }

    public function test_the_status_command_reports_the_switch(): void
    {
        config(['dot_cron.essential_only' => false]);
        $this->artisan('dot:cron-status')->expectsOutputToContain('OFF (everything runs)')->assertSuccessful();

        config(['dot_cron.essential_only' => true]);
        $this->artisan('dot:cron-status')->expectsOutputToContain('ON (non-email jobs paused)')->assertSuccessful();
    }
}
