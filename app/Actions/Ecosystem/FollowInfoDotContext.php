<?php

namespace App\Actions\Ecosystem;

use App\Models\User;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Hub\PersonContext;
use Dot\Connect\Support\Connect;
use Illuminate\Support\Facades\Cache;

/**
 * Keeps a person's companies here in step with InfoDot when they sign in and when InfoDot says something about them
 * changed (R-81).
 *
 * The central sign-in says who the person is and nothing about their companies. This reads the rest from InfoDot (the
 * package keeps the answer for a minute) and, when the answer differs from the one applied last, hands it to the same
 * sync the older sign-in uses (SyncTeamsFromInfoDot), in the shape that sync already reads. So there is one set of
 * rules and one way in and out:
 * - the person joins the companies InfoDot lists, with InfoDot's role and name (an owner or administrator creates the
 *   company's team here; a member joins one that exists); a company that may not use Dot.Pulse is left as it is;
 * - a company they hold here that InfoDot no longer lists is left by that sync's own revocation, exactly as at the
 *   older sign-in: the membership row goes, a current team that was it is cleared, and a company the person owns
 *   here is never detached (it is logged instead). It is the only removal in Dot.Pulse that needs no acting person
 *   (Jetstream's RemoveTeamMember is the team owner's or the member's own act, nothing listens to its event, and
 *   neither path keeps a record of its own).
 *
 * Where this runs. Dot.Pulse is a place people use as themselves: the Floor, posts, communities, lines, profiles and
 * notifications are personal, and a business page is run by the page's OWN people (pulse_entity_members: owner,
 * admin, editor, responder), never by company membership. No page, component or route is opened or closed by which
 * company a person is in, so there is no back office where following the company during a session belongs, and NO
 * request middleware calls this. It runs in two places only: after a central sign-in has completed
 * (PulseProvisioner::afterSignIn), and on InfoDot's own server-to-server event (ApplyConnectEvent). The Floor, search,
 * posts, comments, reactions, follows, lines and messages, notifications, the badge poll, media, business pages
 * (public or managed) and every public or signed link never reach it.
 *
 * What a company membership is worth here, and so what joining or leaving one changes. A company is a Jetstream team
 * linked to InfoDot. It decides: which company the person's signed-in area is checked against (EnsureCompanyEntitled),
 * what the company switcher and the welcome line show, which company a new community post is stamped with, which
 * InfoDot companies a page's owner may link their page to (and whether a linked page still counts as an "InfoDot
 * team member": true while one of the page's owners or admins belongs to that company), and, only if the moderation
 * rules are missing, whether new text waits for a person. Nothing else hangs on it. So when someone leaves a company
 * nothing a person or a business has published is read or changed here: posts, comments, reactions, communities and
 * their members, business pages and the people on them (page roles stay exactly as they are), offers, roles, needs,
 * signals, lines, messages, quotes, follows, blocks, reports, notifications, media and audit records stay as they
 * are and with whom they were. This class never reads, copies, logs or sends any of them: what goes to InfoDot is
 * the person's InfoDot id and nothing else.
 *
 * The business InfoDot says is active becomes the current team at sign-in only. On an event the person stays where
 * they are unless they lose that company.
 */
class FollowInfoDotContext
{
    /** Connect is off, the account is not linked to InfoDot, or InfoDot does not know the person: nothing was read or changed. */
    public const SKIPPED = 'skipped';

    public const UNCHANGED = 'unchanged';

    public const APPLIED = 'applied';

    /** InfoDot says the person is suspended or unverified: nothing is changed here (InfoDot's own sign-in is what refuses them). */
    public const ENDED = 'ended';

    /** How long an applied answer is remembered. A different answer is applied whenever it arrives. */
    private const APPLIED_SECONDS = 86400;

    public function __construct(private PersonContext $context, private SyncTeamsFromInfoDot $sync) {}

    /**
     * @throws ConnectUnavailable when InfoDot cannot be reached and no recent answer is held
     */
    public function __invoke(User $user, bool $atSignIn = false): string
    {
        $uuid = (string) $user->infodot_user_uuid;

        if (! Connect::enabled() || $uuid === '') {
            return self::SKIPPED;
        }

        $context = $this->context->for($uuid);

        if ($context === null) {
            return self::SKIPPED;
        }

        if (($context['person']['status'] ?? null) !== 'active') {
            return self::ENDED;
        }

        $identity = self::identity($context);
        $fingerprint = hash('sha256', (string) json_encode($identity));
        $key = self::appliedKey($user);

        if (! $atSignIn && Cache::get($key) === $fingerprint) {
            return self::UNCHANGED;
        }

        ($this->sync)($user, $identity, followActive: $atSignIn);

        Cache::put($key, $fingerprint, self::APPLIED_SECONDS);

        return self::APPLIED;
    }

    /** Where the fingerprint of the answer applied last for a person is kept. */
    public static function appliedKey(User $user): string
    {
        return 'dotconnect:applied:'.$user->getKey();
    }

    /**
     * The context in the shape the sign-in sync already reads: one entry per company with the role older platforms
     * understand and whether the company may use Dot.Pulse.
     *
     * @param  array<string, mixed>  $context
     * @return array{teams: list<array{uuid: string, name: string, personal: bool, role: string, entitled: bool, access: ?string}>, current_team_uuid: ?string}
     */
    private static function identity(array $context): array
    {
        $teams = [];

        foreach ((array) ($context['companies'] ?? []) as $company) {
            if (! is_array($company) || blank($company['uuid'] ?? null)) {
                continue;
            }

            $teams[] = [
                'uuid' => (string) $company['uuid'],
                'name' => (string) ($company['name'] ?? ''),
                'personal' => (bool) ($company['personal'] ?? false),
                'role' => (string) ($company['role'] ?? ''),
                'entitled' => ($company['access']['allowed'] ?? false) === true,
                'access' => is_string($company['access']['reason'] ?? null) ? $company['access']['reason'] : null,
            ];
        }

        $active = $context['active_company_uuid'] ?? null;

        return ['teams' => $teams, 'current_team_uuid' => is_string($active) && $active !== '' ? $active : null];
    }
}
