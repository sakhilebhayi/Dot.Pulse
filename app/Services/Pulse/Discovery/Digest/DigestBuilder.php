<?php

namespace App\Services\Pulse\Discovery\Digest;

use App\Models\PulseNotificationPref;
use App\Models\PulseSignal;
use App\Models\User;
use App\Notifications\PulseNotice;
use App\Services\Pulse\Discovery\BeatBuilder;
use App\Services\Pulse\Discovery\ContextLoader;
use App\Services\Pulse\Discovery\Matcher;
use App\Services\Pulse\Discovery\SignalPack;
use App\Services\Pulse\Lines\NotificationPrefs;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;

/**
 * What goes in a person's digest: the best new matches since the last one, each with the reason it was picked.
 * "New" means published since the last digest. Returns null when there is nothing real to say, and then no email is sent. It is not marketing: every item is
 * one of the person's own matches, nothing is added to fill space, and a business cannot place anything in it.
 *
 * EA-3 (E-04): a person whose email is daily or weekly gets no Lines or outcome email as things happen (the settings
 * page promises exactly that). Their unread Lines and outcome notifications since the last digest ride in the digest
 * instead, under "Waiting for you", so a reply, a quote or a confirmation still reaches their inbox once a day or week.
 */
class DigestBuilder
{
    public const MIN_SCORE = 20.0;

    /** Transactional categories that wait for the digest when email is daily or weekly (system mail is always sent). */
    public const WAITING_CATEGORIES = ['lines', 'outcomes'];

    private const KIND_LABELS = [
        'offer' => 'Offer', 'need' => 'Need', 'role' => 'Role', 'talent' => 'Professional', 'news' => 'News',
        'ask' => 'Question', 'event' => 'Event', 'collab' => 'Collaboration', 'business' => 'Business',
    ];

    public function __construct(
        private readonly ContextLoader $contexts,
        private readonly Matcher $matcher,
        private readonly BeatBuilder $beats,
    ) {}

    /**
     * Which of these people have at least one match that could make a digest: unseen, undismissed, strong enough, on a
     * live signal published since their last digest (or the default look-back). One statement for the whole batch, so
     * the run does not build a digest, with a dozen queries, for everyone only to find nothing for most of them.
     * This is a pre-filter only: build() still applies every rule and may still say there is nothing to send.
     *
     * @param  list<int>  $userIds
     * @param  array<int, CarbonInterface>  $since  user id => the moment their digest looks back to
     * @param  list<int>  $batched  the people among them whose email is daily or weekly: unread Lines and outcome
     *                              notifications count as news for them (E-04)
     * @return list<int>
     */
    public function usersWithNews(array $userIds, array $since, array $batched = []): array
    {
        if ($userIds === []) {
            return [];
        }

        $earliest = min(array_map(fn (CarbonInterface $c) => $c->getTimestamp(), $since) ?: [now()->subDays(7)->getTimestamp()]);

        $waiting = $batched === [] ? [] : DB::table('notifications')
            ->where('notifiable_type', (new User)->getMorphClass())
            ->whereIn('notifiable_id', $batched)
            ->where('type', PulseNotice::class)
            ->whereNull('read_at')
            ->where('updated_at', '>=', Carbon::createFromTimestamp($earliest))
            ->where(function ($w) {
                foreach (self::WAITING_CATEGORIES as $category) {
                    $w->orWhere('data', 'like', '%"category":"'.$category.'"%');
                }
            })
            ->distinct()->pluck('notifiable_id')->map(fn ($v) => (int) $v)->all();

        return array_values(array_unique(array_merge($waiting, DB::table('pulse_matches as m')
            ->join('pulse_signals as s', 's.id', '=', 'm.signal_id')
            ->whereIn('m.user_id', $userIds)
            ->whereNull('m.dismissed_at')
            ->whereNull('m.seen_at')
            ->where('m.score', '>=', self::MIN_SCORE)
            ->where('s.status', 'live')
            ->where('s.published_at', '>=', Carbon::createFromTimestamp($earliest))
            ->distinct()->pluck('m.user_id')->map(fn ($v) => (int) $v)->all())));
    }

    /**
     * Unread Lines and outcome notifications since the last digest, for a person whose email is daily or weekly and
     * who lets that category reach them by email. Newest first, at most `pulse.digest.max_waiting`.
     *
     * @return array{items: list<array{title: string, body: string, url: string, count: int}>, more: int}
     */
    public function waiting(User $u, ?PulseNotificationPref $prefs, CarbonInterface $since): array
    {
        $none = ['items' => [], 'more' => 0];

        if ($prefs === null || ! in_array($prefs->frequency, ['daily', 'weekly'], true)) {
            return $none;
        }

        $notificationPrefs = app(NotificationPrefs::class);
        $categories = array_values(array_filter(self::WAITING_CATEGORIES, fn (string $c) => $notificationPrefs->allowed($u, $c, 'email')));

        if ($categories === []) {
            return $none;
        }

        $rows = DatabaseNotification::query()
            ->where('notifiable_type', $u->getMorphClass())
            ->where('notifiable_id', $u->id)
            ->where('type', PulseNotice::class)
            ->whereNull('read_at')
            ->where('updated_at', '>=', $since)
            ->where(function ($w) use ($categories) {
                foreach ($categories as $category) {
                    $w->orWhere('data', 'like', '%"category":"'.$category.'"%');
                }
            })
            ->latest('updated_at')->limit(100)->get()
            ->filter(fn (DatabaseNotification $n) => in_array($n->data['category'] ?? null, $categories, true) && trim((string) ($n->data['title'] ?? '')) !== '')
            ->values();

        $max = max(1, (int) config('pulse.digest.max_waiting', 8));

        return [
            'items' => $rows->take($max)->map(fn (DatabaseNotification $n) => [
                'title' => (string) $n->data['title'],
                'body' => (string) ($n->data['body'] ?? ''),
                'url' => (string) ($n->data['url'] ?? $this->manageUrl()),
                'count' => max(1, (int) ($n->data['count'] ?? 1)),
            ])->all(),
            'more' => max(0, $rows->count() - $max),
        ];
    }

    /**
     * @return array{subject: string, intro: string, items: list<array<string, mixed>>, count: int, waiting: list<array<string, mixed>>, waiting_more: int, more: int, since: CarbonInterface, floor_url: string, manage_url: string, unsubscribe_url: string}|null
     */
    public function build(User $u): ?array
    {
        $prefs = PulseNotificationPref::where('user_id', $u->id)->first();
        $since = $prefs?->last_digest_at ?? now()->subDays(($prefs?->frequency === 'weekly') ? 7 : 2);

        $rows = PulseSignal::query()
            ->join('pulse_matches as m', 'm.signal_id', '=', 'pulse_signals.id')
            ->where('m.user_id', $u->id)
            ->whereNull('m.dismissed_at')
            ->whereNull('m.seen_at')
            ->where('m.score', '>=', self::MIN_SCORE)
            ->where('pulse_signals.published_at', '>=', $since)
            ->where('pulse_signals.status', 'live')
            ->where(fn ($w) => $w->whereNull('pulse_signals.expires_at')->orWhere('pulse_signals.expires_at', '>', now()))
            ->whereNotIn('pulse_signals.id', fn ($q) => $q->select('saveable_id')->from('pulse_saves')->where('user_id', $u->id)->where('saveable_type', 'signal'))
            ->orderByDesc('m.score')->orderByDesc('pulse_signals.published_at')
            ->limit(60)
            ->get(['pulse_signals.*', 'm.id as match_id', 'm.score as match_score', 'm.reasons as match_reasons']);

        $waiting = $this->waiting($u, $prefs, $since);

        if ($rows->isEmpty() && $waiting['items'] === []) {
            return null;
        }

        $pack = SignalPack::build($rows);
        $ctx = $this->contexts->loadExclusions($u->id);
        $max = (int) config('pulse.digest.max_items', 6);
        $perKind = [];
        $picked = collect();
        $matches = [];
        $eligible = 0;

        foreach ($rows as $signal) {
            if (! $this->matcher->eligible($ctx, $signal, $pack)) {
                continue;
            }

            $reasons = is_string($signal->match_reasons) ? (json_decode($signal->match_reasons, true) ?: []) : (array) $signal->match_reasons;

            if ($reasons === []) {
                continue; // an item without a reason is never shown
            }

            $eligible++;

            if ($picked->count() >= $max || ($perKind[$signal->kind] ?? 0) >= 3) {
                continue;
            }

            $perKind[$signal->kind] = ($perKind[$signal->kind] ?? 0) + 1;
            $matches[$signal->id] = ['id' => (int) $signal->match_id, 'score' => (float) $signal->match_score, 'reasons' => $reasons];
            $picked->push($signal);
        }

        if ($picked->isEmpty() && $waiting['items'] === []) {
            return null;
        }

        $items = $picked->isEmpty() ? [] : $this->beats->build($u->id, $picked, $pack, $matches)->map(fn ($b) => [
            'signal_id' => $b->signal->id,
            'kind' => $b->kind,
            'kind_label' => self::KIND_LABELS[$b->kind] ?? ucfirst($b->kind),
            'title' => $b->title,
            'excerpt' => $b->excerpt,
            'from' => $b->from['name'],
            'place' => $b->place['label'] ?? null,
            'reason' => $b->reasons[0]['text'] ?? '',
            'reasons' => array_column($b->reasons, 'text'),
            'url' => $b->url ?? $this->floorUrl(),
            'score' => $b->score,
        ])->all();

        $count = count($items);
        $waitingCount = count($waiting['items']) + $waiting['more'];

        [$subject, $intro] = match (true) {
            $count === 0 => [
                $waitingCount === 1 ? '1 thing waiting for you on Pulse' : "{$waitingCount} things waiting for you on Pulse",
                'Here is what happened in your conversations since your last summary.',
            ],
            $count === 1 => ['1 thing on the Floor that fits you', 'One new thing matches what you said you do or need. Here is why.'],
            default => ["{$count} things on the Floor that fit you", "{$count} new things match what you said you do or need. Each one says why."],
        };

        return [
            'subject' => $subject,
            'intro' => $intro,
            'items' => $items,
            'count' => $count,
            'waiting' => $waiting['items'],
            'waiting_more' => $waiting['more'],
            'more' => max(0, $eligible - $count),
            'since' => $since,
            'floor_url' => $this->floorUrl(),
            'manage_url' => $this->manageUrl(),
            'unsubscribe_url' => $this->unsubscribeUrl($u),
        ];
    }

    public function floorUrl(): string
    {
        return Route::has('floor') ? route('floor') : url('/floor');
    }

    public function manageUrl(): string
    {
        return Route::has('me.notifications') ? route('me.notifications') : url('/me/notifications');
    }

    public function unsubscribeUrl(User $u): string
    {
        return Route::has('pulse.digest.unsubscribe')
            ? URL::temporarySignedRoute('pulse.digest.unsubscribe', now()->addDays(90), ['user' => $u->id])
            : $this->manageUrl();
    }
}
