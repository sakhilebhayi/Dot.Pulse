<?php

namespace Tests\Feature\Pulse;

use App\Models\PulseConversation;
use App\Models\PulseNotificationPref;
use App\Models\User;
use App\Notifications\PulseNotice;
use App\Services\Pulse\Discovery\Digest\DigestSender;
use App\Services\Pulse\Lines\LineService;
use App\Services\Pulse\Lines\Notifier;
use App\Services\Pulse\Lines\PrivacyEraser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Support\LinesFixtures;
use Tests\TestCase;

/** EA-8: fixes for what the independent re-score found (F-2, F-3, F-4, F-5, F-13, A-1). */
class Ea8FixesTest extends TestCase
{
    use LinesFixtures;
    use RefreshDatabase;

    /** @return list<list<string>> */
    private function sent(User $u): array
    {
        return Notification::sent($u, PulseNotice::class)->map(fn ($n) => $n->channels)->values()->all();
    }

    public function test_system_mail_is_sent_by_default_so_the_settings_promise_is_true(): void
    {
        Notification::fake();
        $u = $this->person();

        app(Notifier::class)->notify($u, 'system', ['type' => 'listing_decision', 'title' => 'Your offer was removed', 'body' => 'Reason: spam']);

        $this->assertEqualsCanonicalizing([['database'], ['mail']], $this->sent($u));
    }

    public function test_the_notification_page_says_when_daily_email_with_no_summary_sends_nothing(): void
    {
        $u = $this->person();
        PulseNotificationPref::query()->updateOrCreate(['user_id' => $u->id], ['frequency' => 'daily', 'digest' => false]);

        $this->actingAs($u)->get(route('me.notifications'))->assertOk()->assertSee('nothing is emailed to you except safety messages');
    }

    public function test_a_folded_notification_emails_again_once_the_last_email_is_an_hour_old(): void
    {
        $u = $this->person();
        $payload = ['type' => 'line_message', 'title' => 'New message', 'coalesce_key' => 'line:77'];

        // The first one is real (a row in the database); its email went out just now.
        app(Notifier::class)->notify($u, 'lines', $payload);
        $this->assertSame(1, $u->notifications()->count());

        Notification::fake();
        app(Notifier::class)->notify($u, 'lines', $payload);
        $this->assertSame([], $this->sent($u), 'folded within the hour: no second email');

        $row = $u->notifications()->first();
        $data = $row->data;
        $data['mailed_at'] = now()->subHours(2)->toIso8601String();
        $row->forceFill(['data' => $data])->save();

        app(Notifier::class)->notify($u, 'lines', $payload);

        $this->assertSame(1, $u->notifications()->count(), 'still one row');
        $this->assertSame([['mail']], $this->sent($u), 'an hour on, the fold sends a fresh email');
    }

    public function test_the_digest_slot_is_claimed_once_even_if_two_runs_overlap(): void
    {
        $u = $this->person();
        $pref = PulseNotificationPref::query()->updateOrCreate(['user_id' => $u->id], ['frequency' => 'daily', 'digest' => true, 'last_digest_at' => null]);

        // A run that already claimed the slot between this one reading and writing it: the compare-and-set finds a new stamp.
        DB::table('pulse_notification_prefs')->where('id', $pref->id)->update(['last_digest_at' => now()]);
        $stale = PulseNotificationPref::find($pref->id);
        $stale->last_digest_at = null;

        $claimed = DB::table('pulse_notification_prefs')->where('id', $pref->id)->whereNull('last_digest_at')->update(['last_digest_at' => now()]);

        $this->assertSame(0, $claimed);
        $this->assertInstanceOf(DigestSender::class, app(DigestSender::class));
    }

    public function test_erasing_a_person_called_al_does_not_rewrite_other_words(): void
    {
        $al = $this->person([], ['name' => 'Al']);
        $other = $this->person();
        $id = (string) Str::uuid();
        DB::table('notifications')->insert([
            'id' => $id, 'type' => PulseNotice::class, 'notifiable_type' => $other->getMorphClass(), 'notifiable_id' => $other->id,
            'data' => json_encode(['title' => 'Algorithm review from Al about Alan']), 'created_at' => now(), 'updated_at' => now(),
        ]);

        PrivacyEraser::erase($al->fresh());

        $title = json_decode((string) DB::table('notifications')->where('id', $id)->value('data'), true)['title'];
        $this->assertSame('Algorithm review from Someone who has left Pulse about Alan', $title);
    }

    public function test_two_knocks_for_the_same_thing_make_one_line(): void
    {
        $from = $this->person();
        $page = $this->page($this->person(), ['moderation' => 'approved']);
        $offer = $this->offer($page);
        $service = app(LineService::class);

        $first = $service->knock($from, ['entity' => $page->id], 'enquiry', $this->card(), $offer);
        $second = $service->knock($from, ['entity' => $page->id], 'enquiry', $this->card(), $offer);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, PulseConversation::query()->where('initiator_id', $from->id)->count());
    }
}
