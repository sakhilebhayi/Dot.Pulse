<?php

namespace App\Actions\Ecosystem;

use App\Exceptions\ClaimRequired;
use App\Models\PulseProfile;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Turns an InfoDot identity (already proven by the redeem endpoint) into a local user. This is the FALLBACK receiver's
 * matching (the /auth/ecosystem handoff); with DOTSSO_ENABLED the shared package does it, by the same rules.
 *
 * Order: the stored InfoDot user id; else the local account with this verified email (linked now); else, when a local
 * account with that email exists but is unverified, the CLAIM FLOW (ClaimRequired): nothing is replaced, nothing is
 * detached, the person proves the address with a code first. A person InfoDot vouches for who has no account here gets
 * the same state as one created by CreateNewUser (random password, personal team) plus the PulseProfile the dashboard
 * would create on first visit, so they can post immediately.
 *
 * R-54: the old behaviour took an unverified account over by replacing its password. That is gone.
 *
 * Platform roles (PulseProfile.role: moderator, admin) are local decisions. They are never read from the InfoDot
 * payload, never granted here, and an existing profile is never rewritten: firstOrCreate only supplies defaults for a
 * new row.
 */
class ProvisionUserFromInfoDot
{
    /**
     * @param  array<string, mixed>  $identity
     *
     * @throws ClaimRequired when an unverified or unlinked local account holds the address
     */
    public function __invoke(array $identity): ?User
    {
        $email = Str::lower(trim((string) ($identity['user']['email'] ?? '')));

        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false || ($identity['user']['email_verified'] ?? false) !== true) {
            return null;
        }

        $uuid = trim((string) ($identity['user']['uuid'] ?? '')) ?: null;
        $name = trim((string) ($identity['user']['name'] ?? '')) ?: Str::before($email, '@');

        if ($uuid !== null && ($linked = User::query()->where('infodot_user_uuid', $uuid)->first())) {
            $this->syncEmail($linked, $email);
            $this->ensureProfile($linked);

            return $linked;
        }

        $user = User::query()->whereRaw('lower(email) = ?', [$email])->first();

        if ($user) {
            if ($user->infodot_user_uuid !== null && ($uuid === null || ! hash_equals($user->infodot_user_uuid, $uuid))) {
                Log::warning('InfoDot sign-in refused: the local account is linked to a different InfoDot identity.', ['user_id' => $user->id]);

                return null;
            }

            if ($user->email_verified_at !== null) {
                if ($uuid !== null && $user->infodot_user_uuid === null) {
                    $user->forceFill(['infodot_user_uuid' => $uuid])->save();
                }

                $this->ensureProfile($user);

                return $user;
            }

            if ($uuid === null) {
                // Without InfoDot's user id there is nothing a claim could link to; refuse rather than guess.
                Log::notice('InfoDot sign-in refused: unverified local account and no InfoDot user id in the answer.', ['user_id' => $user->id]);

                return null;
            }

            throw new ClaimRequired($user, ['sub' => $uuid, 'email' => $email, 'name' => Str::limit($name, 255, '')]);
        }

        if (! config('ecosystem.infodot.provision', true)) {
            return null;
        }

        return $this->create($email, $name, $uuid);
    }

    /** A new, verified account with a random password, its personal team and its PulseProfile. */
    public function create(string $email, string $name, ?string $uuid): User
    {
        return DB::transaction(function () use ($email, $name, $uuid) {
            $user = new User(['name' => Str::limit($name, 255, ''), 'email' => $email, 'password' => Hash::make(Str::random(48))]);
            $user->forceFill(['email_verified_at' => now(), 'infodot_user_uuid' => $uuid])->save();

            // Same as App\Actions\Fortify\CreateNewUser::createTeam().
            $user->ownedTeams()->save(Team::forceCreate([
                'user_id' => $user->id,
                'name' => explode(' ', $user->name, 2)[0]."'s Team",
                'personal_team' => true,
            ]));

            $this->ensureProfile($user);

            return $user;
        });
    }

    /**
     * S-01: InfoDot owns the email address. A linked account takes the verified address InfoDot vouches for at each
     * sign-in, so the address this app matches invitations on is always the one InfoDot proved. When another local
     * account already holds that address nothing is changed (no account is ever taken over); the conflict is logged.
     */
    public function syncEmail(User $user, string $email): void
    {
        $email = Str::lower(trim($email));

        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false || Str::lower((string) $user->email) === $email) {
            return;
        }

        if (User::query()->whereRaw('lower(email) = ?', [$email])->whereKeyNot($user->id)->exists()) {
            Log::warning('InfoDot email not synced: another local account holds that address.', ['user_id' => $user->id]);

            return;
        }

        $user->forceFill(['email' => $email, 'email_verified_at' => now()])->save();
    }

    /** Same defaults as the dashboard route and the profile form; an existing row (and its role) is left alone. */
    public function ensureProfile(User $user): void
    {
        PulseProfile::firstOrCreate(
            ['user_id' => $user->id],
            ['role' => 'customer', 'community_points' => 0],
        );
    }
}
