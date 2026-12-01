<?php

namespace Tests\Feature\Sso;

use App\Http\Middleware\EnsureCompanyEntitled;
use App\Models\Team;
use App\Models\User;
use App\Sso\PulseProvisioner;
use Dot\SsoClient\Tests\Support\FakeIdp;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Business\BusinessTestCase;

/**
 * EA-1 S-01 and S-02 on the OpenID Connect sign-in: InfoDot's verified address replaces the stored one at each
 * sign-in, and the R-50 entitlement decision the legacy receiver makes is made here too, failing closed for the
 * personal workspace.
 */
class OidcEntitlementAndEmailTest extends BusinessTestCase
{
    private const ACME = '11111111-1111-4111-8111-111111111111';

    private const GLOBEX = '22222222-2222-4222-8222-222222222222';

    private FakeIdp $idp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->idp = (new FakeIdp)->install();
        config([
            'dotsso.provisioner' => PulseProvisioner::class,
            'dotsso.enabled' => true,
            'ecosystem.infodot.redeem_url' => 'https://infodot.test/api/ecosystem/redeem',
            'ecosystem.infodot.secret' => 'service-secret',
            'ecosystem.infodot.platform' => 'pulse',
            'ecosystem.infodot.entitlement_check' => false,
        ]);
        Mail::fake();
    }

    private function signInVia(array $claims = [])
    {
        $response = $this->get('/sso/login')->assertRedirect();
        $authorize = FakeIdp::authorizeParams($response->headers->get('Location'));

        return $this->get('/sso/callback?'.http_build_query(['code' => $this->idp->approve($authorize, $claims), 'state' => $authorize['state']]));
    }

    /** InfoDot's read endpoint for one company (Pulse is not core). */
    private function infodotSays(string $uuid, bool $entitled, bool $core = false): void
    {
        Http::fake(['https://infodot.test/api/ecosystem/companies/'.$uuid.'/platforms*' => Http::response([
            'platform' => 'pulse',
            'company' => ['uuid' => $uuid, 'personal' => false],
            'platforms' => [['key' => 'pulse', 'name' => 'Dot.Pulse', 'status' => $entitled ? 'active' : 'suspended', 'entitled' => $entitled, 'is_core' => $core]],
        ])]);
        // The header's platform switcher reads the same endpoint under its own key; park it.
        Cache::put('infodot:platforms:pulse:'.strtolower($uuid), ['ok' => false, 'personal' => false, 'rows' => []], 3600);
    }

    private function linkedPerson(string $email = 'old@example.test'): User
    {
        $user = $this->person(['email' => $email]);
        $user->forceFill(['infodot_user_uuid' => 'uuid-1111'])->save();
        $user->ownedTeams()->save(Team::forceCreate(['user_id' => $user->id, 'name' => 'Own', 'personal_team' => true]));
        $user->forceFill(['current_team_id' => $user->ownedTeams()->first()->id])->save();

        return $user->fresh();
    }

    private function companyFor(User $user, string $uuid, string $name): Team
    {
        $team = Team::forceCreate(['user_id' => $user->id, 'name' => $name, 'personal_team' => false, 'infodot_team_uuid' => $uuid]);

        return $team;
    }

    // ---- S-01 -------------------------------------------------------------------------------------------------

    public function test_the_verified_address_from_infodot_replaces_the_stored_one_at_sign_in(): void
    {
        $user = $this->linkedPerson('old@example.test');
        $user->forceFill(['email_verified_at' => null])->save();

        $this->signInVia(['sub' => 'uuid-1111', 'email' => 'New@Example.test'])->assertRedirect();

        $this->assertAuthenticatedAs($user);
        $this->assertSame('new@example.test', $user->fresh()->email);
        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    public function test_an_address_another_account_holds_is_not_taken_over(): void
    {
        $user = $this->linkedPerson('old@example.test');
        $other = $this->person(['email' => 'taken@example.test']);

        $this->signInVia(['sub' => 'uuid-1111', 'email' => 'taken@example.test'])->assertRedirect();

        $this->assertAuthenticatedAs($user);
        $this->assertSame('old@example.test', $user->fresh()->email);
        $this->assertSame('taken@example.test', $other->fresh()->email);
    }

    // ---- S-02 -------------------------------------------------------------------------------------------------

    public function test_with_the_check_on_a_person_with_no_entitled_company_is_refused_like_on_the_legacy_path(): void
    {
        config(['ecosystem.infodot.entitlement_check' => true]);
        Http::fake();
        $user = $this->linkedPerson('ada@example.test');

        $this->signInVia(['sub' => 'uuid-1111', 'email' => 'ada@example.test']);

        $this->assertAuthenticatedAs($user);
        $this->assertFalse(session(EnsureCompanyEntitled::PERSONAL), 'the personal workspace fails closed');
        $this->get(route('floor'))->assertStatus(403);
    }

    public function test_an_entitled_company_carries_on_and_the_personal_workspace_stays_refused(): void
    {
        config(['ecosystem.infodot.entitlement_check' => true]);
        $user = $this->linkedPerson('ada@example.test');
        $acme = $this->companyFor($user, self::ACME, 'Acme Ltd');
        $user->forceFill(['current_team_id' => $acme->id])->save();
        $this->infodotSays(self::ACME, true);

        $this->signInVia(['sub' => 'uuid-1111', 'email' => 'ada@example.test']);

        $this->assertFalse(session(EnsureCompanyEntitled::PERSONAL));
        $this->get(route('floor'))->assertOk();
    }

    public function test_a_core_platform_answer_opens_the_personal_workspace(): void
    {
        config(['ecosystem.infodot.entitlement_check' => true]);
        $user = $this->linkedPerson('ada@example.test');
        $this->companyFor($user, self::ACME, 'Acme Ltd');
        $this->infodotSays(self::ACME, true, core: true);

        $this->signInVia(['sub' => 'uuid-1111', 'email' => 'ada@example.test']);

        $this->assertTrue(session(EnsureCompanyEntitled::PERSONAL));
        $this->get(route('floor'))->assertOk();
    }

    public function test_a_current_company_that_lost_pulse_is_left_for_an_entitled_one(): void
    {
        config(['ecosystem.infodot.entitlement_check' => true]);
        $user = $this->linkedPerson('ada@example.test');
        $acme = $this->companyFor($user, self::ACME, 'Acme Ltd');
        $globex = $this->companyFor($user, self::GLOBEX, 'Globex');
        $user->forceFill(['current_team_id' => $acme->id])->save();
        $this->infodotSays(self::ACME, false);
        $this->infodotSays(self::GLOBEX, true);

        $this->signInVia(['sub' => 'uuid-1111', 'email' => 'ada@example.test']);

        $this->assertSame($globex->id, $user->fresh()->current_team_id);
        $this->get(route('floor'))->assertOk();
    }

    public function test_an_oidc_session_without_the_decision_fails_closed_for_the_personal_workspace(): void
    {
        config(['ecosystem.infodot.entitlement_check' => true]);
        Http::fake();
        $user = $this->linkedPerson('ada@example.test');

        $this->actingAs($user)->withSession(['dotsso.session' => ['sub' => 'uuid-1111', 'at_ms' => 1, 'id_token' => 'x']])
            ->get(route('floor'))->assertStatus(403);

        // A local or legacy session with nothing remembered carries on as before.
        $this->flushSession();
        $this->actingAs($user)->get(route('floor'))->assertOk();
    }

    public function test_with_the_check_off_nothing_is_remembered_and_the_person_carries_on(): void
    {
        $user = $this->linkedPerson('ada@example.test');

        $this->signInVia(['sub' => 'uuid-1111', 'email' => 'ada@example.test']);

        $this->assertNull(session(EnsureCompanyEntitled::PERSONAL));
        $this->get(route('floor'))->assertOk();
    }
}
