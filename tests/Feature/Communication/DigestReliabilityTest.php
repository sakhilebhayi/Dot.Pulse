<?php

namespace Tests\Feature\Communication;

use App\Console\Commands\PulseDigest;
use App\Models\PulseMatch;
use App\Models\User;
use App\Notifications\PulseNotice;
use App\Services\Pulse\Discovery\Digest\DigestBuilder;
use App\Services\Pulse\Discovery\Digest\DigestNotification;
use App\Services\Pulse\Discovery\Digest\DigestSender;
use App\Services\Pulse\Lines\Notifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Tests\Support\DiscoveryFixtures;
use Tests\TestCase;

/** EA-3: E-02 (digest refreshes its own people's matches), E-03 (one failure does not stop the run), E-04 (Lines items for daily and weekly people). */
class DigestReliabilityTest extends TestCase
{
    use DiscoveryFixtures;
    use RefreshDatabase;

    private object $geo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->geo = $this->dGeo();
        $this->travelTo(now('UTC')->setDate(2026, 11, 10)->setTime(5, 45)); // 07:45 in Johannesburg: digest hour 07:30
    }

    /** A buyer who needs bookkeeping and a business nearby that offers it, published after the matcher last ran. */
    private function buyerWithAFreshOffer(): array
    {
        $buyer = $this->dUser(['place' => $this->geo->jhb]);
        $this->dNeed($buyer, ['title' => 'Need a bookkeeper', 'tags' => ['bookkeeping'], 'place_id' => $this->geo->jhb->id]);
        $this->dPrefs($buyer);
        $seller = $this->dUser();
        $signal = $this->dOfferSignal($this->dEntity($seller), ['bookkeeping'], ['place' => $this->geo->jhb, 'title' => 'Monthly bookkeeping']);
        PulseMatch::query()->where('user_id', $buyer->id)->delete(); // nothing stored: pulse:match is paused

        return [$buyer, $seller, $signal];
    }

    // -- E-02 ------------------------------------------------------------------------------------------------------

    public function test_without_the_refresh_a_paused_matcher_starves_the_digest(): void
    {
        config(['pulse.digest.refresh_matches' => false]);
        [$buyer] = $this->buyerWithAFreshOffer();
        Notification::fake();

        $this->artisan('pulse:digest')->assertSuccessful();

        Notification::assertNotSentTo($buyer, DigestNotification::class);
    }

    public function test_the_digest_run_refreshes_the_matches_of_the_people_it_writes_to(): void
    {
        [$buyer, , $signal] = $this->buyerWithAFreshOffer();
        Notification::fake();

        $this->artisan('pulse:digest')->assertSuccessful();

        $this->assertDatabaseHas('pulse_matches', ['user_id' => $buyer->id, 'signal_id' => $signal->id]);
        Notification::assertSentTo($buyer, DigestNotification::class, fn ($n) => in_array('Monthly bookkeeping', array_column($n->digest['items'], 'title'), true));
    }

    public function test_the_refresh_keeps_the_matcher_checks_a_blocked_business_never_arrives(): void
    {
        [$buyer, $seller] = $this->buyerWithAFreshOffer();
        $this->dBlock($buyer, $seller);
        Notification::fake();

        $this->artisan('pulse:digest')->assertSuccessful();

        $this->assertSame(0, PulseMatch::where('user_id', $buyer->id)->count());
        Notification::assertNotSentTo($buyer, DigestNotification::class);
    }

    public function test_the_refresh_is_idempotent_bounded_and_skips_people_not_due(): void
    {
        [$buyer] = $this->buyerWithAFreshOffer();
        $notDue = $this->dUser(['place' => $this->geo->jhb]);
        $this->dNeed($notDue, ['tags' => ['bookkeeping'], 'place_id' => $this->geo->jhb->id]);
        $this->dPrefs($notDue, ['digest_hour' => '18:00']);
        PulseMatch::query()->where('user_id', $notDue->id)->delete();
        Notification::fake();

        $this->artisan('pulse:digest --dry')->assertSuccessful();
        $this->assertSame(0, PulseMatch::count(), 'a dry run changes nothing');

        $this->artisan('pulse:digest')->assertSuccessful();
        $rows = PulseMatch::where('user_id', $buyer->id)->get(['signal_id', 'score'])->toArray();
        $this->assertNotEmpty($rows);
        $this->assertSame(0, PulseMatch::where('user_id', $notDue->id)->count(), 'only people who are due are refreshed');
        $this->assertTrue(Cache::has(PulseDigest::REFRESHED.$buyer->id));

        // Running again changes nothing (and the marker skips the work).
        $this->artisan('pulse:digest')->assertSuccessful();
        $this->assertSame($rows, PulseMatch::where('user_id', $buyer->id)->get(['signal_id', 'score'])->toArray());

        // The cap holds: with room for nobody, nothing is recomputed.
        Cache::flush();
        PulseMatch::query()->delete();
        DB::table('pulse_notification_prefs')->update(['last_digest_at' => null]);
        config(['pulse.digest.refresh_max_people' => 0]);
        $this->artisan('pulse:digest')->assertSuccessful();
        $this->assertSame(0, PulseMatch::count());
    }

    // -- E-03 ------------------------------------------------------------------------------------------------------

    public function test_one_failed_digest_does_not_stop_the_run_and_is_retried_later(): void
    {
        config(['pulse.digest.refresh_matches' => false]);
        $people = collect(range(1, 3))->map(function () {
            $u = $this->dUser();
            $this->dPrefs($u);
            $s = $this->dSignal(['owner_id' => $this->dUser()->id, 'kind' => 'news', 'subject_type' => 'post', 'published_at' => now()->subHours(3)]);
            $this->dMatch($u, $s, 60.0, [['code' => 'topic', 'text' => 'News you follow.', 'weight' => 60, 'ref' => 'x']]);

            return $u;
        });
        $broken = $people[0];

        $this->app->bind(DigestSender::class, fn ($app) => new class($app->make(DigestBuilder::class), $broken->id) extends DigestSender
        {
            public function __construct(DigestBuilder $builder, private readonly int $brokenId)
            {
                parent::__construct($builder);
            }

            public function send(User $u): bool
            {
                if ($u->id === $this->brokenId) {
                    throw new RuntimeException('Expected response code 250 but got 451');
                }

                return parent::send($u);
            }
        });
        Notification::fake();

        $this->artisan('pulse:digest')->expectsOutputToContain('failed: 1')->assertSuccessful();

        Notification::assertSentTo($people[1], DigestNotification::class);
        Notification::assertSentTo($people[2], DigestNotification::class);
        $this->assertNull(DB::table('pulse_notification_prefs')->where('user_id', $broken->id)->value('last_digest_at'), 'not marked sent, so the next hour tries again');
    }

    // -- E-04 ------------------------------------------------------------------------------------------------------

    public function test_daily_people_get_their_unread_lines_items_in_the_digest(): void
    {
        config(['mail.default' => 'array']);
        $u = $this->dUser();
        $this->dPrefs($u, ['frequency' => 'daily']);

        app(Notifier::class)->notify($u, 'lines', ['type' => 'line_reply', 'title' => 'Wildfig replied to your enquiry', 'body' => 'About: geyser & taps']);
        app(Notifier::class)->notify($u, 'outcomes', ['type' => 'outcome_confirmed', 'title' => 'Your job was confirmed']);
        app(Notifier::class)->notify($u, 'lines', ['type' => 'line_read', 'title' => 'Already read']);
        $u->unreadNotifications()->get()->firstWhere('data.title', 'Already read')->markAsRead();

        $this->assertCount(0, Mail::mailer('array')->getSymfonyTransport()->messages(), 'nothing is emailed as it happens');

        $this->assertTrue(app(DigestSender::class)->send($u), 'no matches, but Lines items are real news');

        $mail = Mail::mailer('array')->getSymfonyTransport()->messages()->first()->getOriginalMessage();
        $this->assertSame('2 things waiting for you on Pulse', $mail->getSubject());
        $this->assertStringContainsString('Waiting for you', $mail->getHtmlBody());
        $this->assertStringContainsString('Wildfig replied to your enquiry', $mail->getHtmlBody());
        $this->assertStringContainsString('About: geyser &amp; taps', $mail->getHtmlBody(), 'escaped in HTML');
        $this->assertStringContainsString('Your job was confirmed', $mail->getTextBody());
        $this->assertStringNotContainsString('Already read', $mail->getHtmlBody());
    }

    public function test_the_command_finds_daily_people_with_only_lines_items_and_leaves_instant_people_alone(): void
    {
        config(['pulse.digest.refresh_matches' => false]);
        $daily = $this->dUser();
        $this->dPrefs($daily, ['frequency' => 'daily']);
        $instant = $this->dUser();
        $this->dPrefs($instant, ['frequency' => 'instant']);
        $noLinesMail = $this->dUser();
        $this->dPrefs($noLinesMail, ['frequency' => 'daily', 'categories' => ['lines' => ['in_app' => true, 'email' => false]]]);

        foreach ([$daily, $instant, $noLinesMail] as $u) {
            app(Notifier::class)->notify($u, 'lines', ['type' => 'line_reply', 'title' => 'A reply']);
        }
        Notification::fake();

        $this->artisan('pulse:digest')->assertSuccessful();

        Notification::assertSentTo($daily, DigestNotification::class, fn ($n) => $n->digest['waiting'][0]['title'] === 'A reply');
        Notification::assertNotSentTo($instant, DigestNotification::class); // they had the email when it happened
        Notification::assertNotSentTo($noLinesMail, DigestNotification::class); // they said no Lines email at all
    }

    public function test_lines_items_already_in_a_digest_are_not_repeated(): void
    {
        $u = $this->dUser();
        $this->dPrefs($u, ['frequency' => 'daily']);
        app(Notifier::class)->notify($u, 'lines', ['type' => 'line_reply', 'title' => 'A reply']);
        $this->assertSame(1, DB::table('notifications')->where('type', PulseNotice::class)->count());

        $this->assertCount(1, app(DigestBuilder::class)->build($u)['waiting']);
        $this->travel(1)->minutes();
        DB::table('pulse_notification_prefs')->update(['last_digest_at' => now()]);
        $this->travel(1)->minutes();

        $this->assertNull(app(DigestBuilder::class)->build($u));
    }
}
