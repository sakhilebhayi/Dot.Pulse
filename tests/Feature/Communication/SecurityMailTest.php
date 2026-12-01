<?php

namespace Tests\Feature\Communication;

use App\Actions\Jetstream\InviteTeamMember;
use App\Livewire\Pulse\Me\Privacy;
use App\Mail\SsoClaimCodeMail;
use App\Models\User;
use App\Notifications\PulseNotice;
use App\Notifications\StepUpCode;
use App\Services\Pulse\Lines\StepUp;
use App\Support\MailSafety;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Features;
use Livewire\Livewire;
use Tests\Support\LinesFixtures;
use Tests\TestCase;

/** EA-3: E-06 (security mail when SMTP is down), E-07 (sender fallback), E-08 (no codes in the log). */
class SecurityMailTest extends TestCase
{
    use LinesFixtures;
    use RefreshDatabase;

    private string $mailLog;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mailLog = storage_path('logs/ea3-mail-test.log');
        File::delete($this->mailLog);
    }

    protected function tearDown(): void
    {
        File::delete($this->mailLog);
        parent::tearDown();
    }

    /** A real SMTP mailer pointed at a port nothing listens on: every send fails the way a dead mail server does. */
    private function smtpIsDown(): void
    {
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp' => ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1, 'timeout' => 2, 'local_domain' => 'localhost'],
        ]);
        Mail::purge('smtp');
    }

    private function mailOnlyLogs(): void
    {
        config([
            'logging.channels.ea3mail' => ['driver' => 'single', 'path' => $this->mailLog, 'level' => 'debug'],
            'mail.default' => 'log',
            'mail.mailers.log' => ['transport' => 'log', 'channel' => 'ea3mail'],
        ]);
        Mail::purge('log');
    }

    // -- E-06 ------------------------------------------------------------------------------------------------------

    public function test_a_step_up_code_that_cannot_be_sent_says_so_and_uses_nothing_up(): void
    {
        config(['pulse.privacy.step_up_code' => 'on']);
        $this->smtpIsDown();
        $me = $this->person();

        foreach (range(1, 4) as $try) {
            try {
                app(StepUp::class)->sendCode($me, StepUp::EXPORT);
                $this->fail('a failed send must be reported to the person');
            } catch (ValidationException $e) {
                $this->assertSame('We could not send the email just now. Nothing was used up: try again in a few minutes.', $e->errors()['code'][0], "try {$try}");
            }
        }

        $this->assertSame(0, RateLimiter::attempts("pulse-stepup-send:export:{$me->id}"), 'the hourly limit is not spent by failures');
        $this->assertNull(Cache::get("pulse:stepup:export:{$me->id}"), 'no code is left waiting that nobody received');
    }

    public function test_the_privacy_page_shows_the_message_instead_of_an_error_page(): void
    {
        config(['pulse.privacy.step_up_code' => 'on']);
        $this->smtpIsDown();
        $me = $this->person();

        Livewire::actingAs($me)->test(Privacy::class)->call('startExport')->call('sendCode', 'export')
            ->assertHasErrors(['code'])
            ->assertSet('codeSent', false);
    }

    public function test_an_invitation_that_cannot_be_sent_is_taken_back_with_a_clear_message(): void
    {
        $this->smtpIsDown();
        $owner = User::factory()->withPersonalTeam()->create();

        try {
            app(InviteTeamMember::class)->invite($owner, $owner->currentTeam, 'colleague@example.com', 'admin');
            $this->fail('a failed invitation must be reported to the person');
        } catch (ValidationException $e) {
            $this->assertSame('addTeamMember', $e->errorBag);
            $this->assertStringContainsString('could not send the invitation email', $e->errors()['email'][0]);
        }

        $this->assertCount(0, $owner->currentTeam->fresh()->teamInvitations, 'nothing left behind to block a retry');
    }

    public function test_a_password_reset_with_mail_down_answers_the_same_as_always(): void
    {
        if (! Features::enabled(Features::resetPasswords())) {
            $this->markTestSkipped('Password resets are not enabled.');
        }

        $this->smtpIsDown();
        $user = User::factory()->create();

        $this->post('/forgot-password', ['email' => $user->email])->assertRedirect()->assertSessionHas('status', trans('passwords.sent'));
        $this->post('/forgot-password', ['email' => 'nobody-'.$user->email])->assertSessionHas('status', trans('passwords.sent'));
        $this->assertStringContainsString('If nothing arrives', trans('passwords.sent'));
    }

    // -- E-08 ------------------------------------------------------------------------------------------------------

    public function test_codes_never_reach_the_log_when_the_mailer_only_logs(): void
    {
        $this->mailOnlyLogs();
        $me = $this->person();

        $me->notify(new StepUpCode('481516', 'export', 10));
        Mail::to('someone@example.com')->send(new SsoClaimCodeMail('Someone', '234223', 10));
        $me->notifyNow(new PulseNotice(['title' => 'An ordinary notice 777777'], ['mail']));

        $log = File::get($this->mailLog);
        $this->assertStringNotContainsString('481516', $log);
        $this->assertStringNotContainsString('234223', $log);
        $this->assertSame(2, substr_count($log, MailSafety::HIDDEN));
        $this->assertStringContainsString('Your Dot.Pulse confirmation code', $log, 'the subject still shows that a message went');
        $this->assertStringContainsString('An ordinary notice 777777', $log, 'other mail is left alone');
    }

    public function test_a_real_mailer_still_carries_the_code(): void
    {
        config(['mail.default' => 'array']);
        $me = $this->person();

        $me->notify(new StepUpCode('481516', 'export', 10));

        $this->assertStringContainsString('481516', Mail::mailer('array')->getSymfonyTransport()->messages()->first()->getOriginalMessage()->getTextBody());
    }

    // -- E-07 ------------------------------------------------------------------------------------------------------

    public function test_an_unset_empty_or_literal_null_sender_falls_back_to_the_platform_address(): void
    {
        foreach ([null, '', 'null', '(null)'] as $value) {
            $config = $this->mailConfigWith(['MAIL_FROM_ADDRESS' => $value, 'MAIL_FROM_NAME' => $value]);

            $this->assertSame('no-reply@infodot.co.za', $config['from']['address'], var_export($value, true));
            $this->assertSame('Dot.Pulse', $config['from']['name'], var_export($value, true));
        }

        $config = $this->mailConfigWith(['MAIL_FROM_ADDRESS' => 'pulse@infodot.co.za', 'MAIL_FROM_NAME' => 'Pulse']);
        $this->assertSame('pulse@infodot.co.za', $config['from']['address']);
        $this->assertSame('Pulse', $config['from']['name']);
    }

    /** config/mail.php as it reads with these environment values. */
    private function mailConfigWith(array $env): array
    {
        $saved = [];

        foreach ($env as $key => $value) {
            $saved[$key] = [$_ENV[$key] ?? null, $_SERVER[$key] ?? null, getenv($key)];

            if ($value === null) {
                unset($_ENV[$key], $_SERVER[$key]);
                putenv($key);
            } else {
                $_ENV[$key] = $_SERVER[$key] = $value;
                putenv("{$key}={$value}");
            }
        }

        try {
            return require base_path('config/mail.php');
        } finally {
            foreach ($saved as $key => [$env, $server, $put]) {
                $env === null ? $_ENV = array_diff_key($_ENV, [$key => 1]) : $_ENV[$key] = $env;
                $server === null ? $_SERVER = array_diff_key($_SERVER, [$key => 1]) : $_SERVER[$key] = $server;
                $put === false ? putenv($key) : putenv("{$key}={$put}");
            }
        }
    }
}
