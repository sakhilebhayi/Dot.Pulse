<?php

namespace App\Actions\Ecosystem;

use App\Http\Middleware\EnsureCompanyEntitled;
use App\Models\Team;
use App\Models\User;
use App\Services\InfoDot\EntitlementClient;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The R-50 entitlement decision for a sign-in through InfoDot's OpenID Connect provider (S-02).
 *
 * The legacy receiver (/auth/ecosystem) gets InfoDot's list of the person's companies, each marked `entitled`, and
 * from it syncs the teams, refuses a person with no entitled company, and remembers whether their personal workspace
 * may use Pulse. The OIDC token carries none of that (sub, email, name only), so this asks InfoDot's read endpoint
 * about every InfoDot company the person already belongs to here, and:
 *
 * - moves the person off a current company InfoDot says no longer holds Pulse (to an entitled company, else their
 *   personal workspace), as SyncTeamsFromInfoDot does;
 * - always records the personal-workspace decision in the session (EnsureCompanyEntitled::PERSONAL). It FAILS CLOSED:
 *   a personal workspace may use Pulse only when InfoDot says Pulse is a core platform (`is_core: true`) or the
 *   owner sets PULSE_PERSONAL_WORKSPACE=true. Pulse is not core, so a person with no entitled company sees the plain
 *   refusal page, exactly as the legacy receiver refuses them.
 *
 * Memberships are not added or revoked here: InfoDot's token does not list companies. That needs a teams claim from
 * InfoDot (owner item); until then the per-request check in EnsureCompanyEntitled keeps refusing a company that has
 * lost the platform. Never blocks the sign-in itself, and does nothing when the entitlement check is switched off.
 */
class ApplyEntitlementAtSignIn
{
    public function __construct(private readonly EntitlementClient $entitlements) {}

    public function __invoke(User $user): void
    {
        if (! request()->hasSession()) {
            return;
        }

        $session = request()->session();

        if (! $this->entitlements->enabled()) {
            $session->forget(EnsureCompanyEntitled::PERSONAL);

            return;
        }

        $answers = [];

        try {
            foreach ($user->allTeams() as $team) {
                if (! $team->personal_team && filled($team->infodot_team_uuid)) {
                    $answers[$team->id] = $this->entitlements->forCompany((string) $team->infodot_team_uuid);
                }
            }
        } catch (Throwable $e) {
            report($e);
        }

        $core = collect($answers)->contains(fn ($a) => is_array($a) && ($a['is_core'] ?? null) === true);
        $personal = $core || (bool) config('ecosystem.infodot.personal_workspace', false);

        $session->put(EnsureCompanyEntitled::PERSONAL, $personal);

        $this->leaveRefusedCompany($user, $answers);
    }

    /** @param array<int, array<string, mixed>|null> $answers by team id */
    private function leaveRefusedCompany(User $user, array $answers): void
    {
        $current = $user->current_team_id;
        $answer = $current !== null ? ($answers[$current] ?? null) : null;

        if (! is_array($answer) || ($answer['entitled'] ?? null) !== false) {
            return;
        }

        $next = $user->allTeams()->first(fn (Team $t) => is_array($answers[$t->id] ?? null) && ($answers[$t->id]['entitled'] ?? null) === true)
            ?? $user->personalTeam();

        if ($next && $next->id !== $current) {
            $user->switchTeam($next);
            $user->unsetRelation('currentTeam');
            Log::info('Signed in on a company that no longer holds Pulse; moved to another workspace.', ['user_id' => $user->id]);
        }
    }
}
