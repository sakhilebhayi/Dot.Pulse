<?php

namespace App\Console\Commands;

use App\Models\PulseNotificationPref;
use App\Models\User;
use App\Services\Pulse\Discovery\Digest\DigestBuilder;
use App\Services\Pulse\Discovery\Digest\DigestSender;
use App\Services\Pulse\Discovery\Matcher;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Throwable;

class PulseDigest extends Command
{
    protected $signature = 'pulse:digest {--user= : Send to one user id now, if they want a digest} {--dry : Say who would get one, send nothing}';

    protected $description = 'Send the Dot.Pulse digest to people whose digest hour has come in their timezone (only when there is something real)';

    /** Cache key prefix marking that a person's matches were refreshed by a digest run. */
    public const REFRESHED = 'pulse:digest:refreshed:';

    private int $refreshed = 0;

    private ?float $refreshDeadline = null;

    public function handle(DigestSender $sender, DigestBuilder $builder, Matcher $matcher): int
    {
        if ($id = $this->option('user')) {
            $user = User::find($id);
            $sent = false;

            if ($user !== null) {
                $this->refreshMatches(collect([$user->id]), $matcher);
                $sent = $this->sendOne($sender, $user);
            }

            $this->info($sent ? 'Digest sent.' : 'Nothing sent.');

            return self::SUCCESS;
        }

        $sent = $due = $failed = 0;
        $dry = (bool) $this->option('dry');
        $budget = (int) config('pulse.digest.refresh_budget_seconds', 120);
        $this->refreshDeadline = $budget > 0 ? microtime(true) + $budget : null;

        PulseNotificationPref::query()
            ->where('digest', true)
            ->whereIn('frequency', ['instant', 'daily', 'weekly'])
            ->orderBy('id')
            ->chunkById(200, function ($prefs) use ($sender, $builder, $matcher, &$sent, &$due, &$failed, $dry) {
                $dueNow = $prefs->filter(fn ($pref) => $sender->dueFor($pref, now()))->values();

                if ($dueNow->isEmpty()) {
                    return;
                }

                $due += $dueNow->count();

                if ($dry) {
                    foreach ($dueNow as $pref) {
                        $this->line("Would send to user {$pref->user_id}");
                    }

                    return;
                }

                // E-02: pulse:match is paused under the owner's essential-cron order, so bring the matches of the people
                // this run is about to write to up to date first. Only people who are due, bounded per run.
                $this->refreshMatches($dueNow->pluck('user_id'), $matcher);

                // Who could have anything to say, for the whole chunk in one statement; the rest are skipped without a build.
                $since = $dueNow->mapWithKeys(fn ($p) => [$p->user_id => $p->last_digest_at ?? now()->subDays($p->frequency === 'weekly' ? 7 : 2)])->all();
                $batched = $dueNow->whereIn('frequency', ['daily', 'weekly'])->pluck('user_id')->map(fn ($v) => (int) $v)->all();
                $worth = array_flip($builder->usersWithNews($dueNow->pluck('user_id')->map(fn ($v) => (int) $v)->all(), $since, $batched));
                $users = User::query()->whereIn('id', $dueNow->pluck('user_id'))->get()->keyBy('id');

                foreach ($dueNow as $pref) {
                    $user = isset($worth[$pref->user_id]) ? $users->get($pref->user_id) : null;

                    if ($user === null) {
                        continue;
                    }

                    $result = $this->sendOne($sender, $user);
                    $result === true ? $sent++ : ($result === null ? $failed++ : null);
                }
            });

        $this->info("Due: {$due}, sent: {$sent}".($failed > 0 ? ", failed: {$failed} (reported; retried next hour inside the grace window)" : '').($this->refreshed > 0 ? ", matches refreshed for: {$this->refreshed}" : ''));

        return self::SUCCESS;
    }

    /**
     * E-03: one person's failure (an SMTP error, a bad address, a broken item) is reported and the run goes on. Their
     * last_digest_at is not moved, so the next hourly run inside the grace window tries again.
     *
     * @return bool|null true sent, false nothing to send, null failed
     */
    private function sendOne(DigestSender $sender, User $user): ?bool
    {
        try {
            return $sender->send($user);
        } catch (Throwable $e) {
            report($e);
            $this->warn("Digest for user {$user->id} failed: ".class_basename($e));

            return null;
        }
    }

    /**
     * Recompute the matches of these people with the same Matcher the paused `pulse:match` uses (same eligibility,
     * consent, mute and block checks; an upsert, so running it twice changes nothing). Skipped for anyone refreshed in
     * the last `refresh_fresh_minutes`, capped at `refresh_max_people` people and `refresh_budget_seconds` per run.
     * A failure for one person is reported and that person's digest uses the matches already stored.
     *
     * @param  Collection<int, int|string>  $userIds
     */
    private function refreshMatches(Collection $userIds, Matcher $matcher): void
    {
        if (! config('pulse.digest.refresh_matches', true)) {
            return;
        }

        $max = (int) config('pulse.digest.refresh_max_people', 300);
        $fresh = max(1, (int) config('pulse.digest.refresh_fresh_minutes', 180));

        foreach (User::query()->whereIn('id', $userIds->all())->orderBy('id')->get(['id']) as $user) {
            if ($this->refreshed >= $max || ($this->refreshDeadline !== null && microtime(true) >= $this->refreshDeadline)) {
                return;
            }

            try {
                if (Cache::has(self::REFRESHED.$user->id)) {
                    continue;
                }

                $matcher->forUser($user);
                Cache::put(self::REFRESHED.$user->id, true, now()->addMinutes($fresh));
                $this->refreshed++;
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
