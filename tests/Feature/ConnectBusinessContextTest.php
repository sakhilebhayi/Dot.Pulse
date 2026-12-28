<?php

namespace Tests\Feature;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Actions\Ecosystem\SyncTeamsFromInfoDot;
use App\Http\Middleware\EnsureCompanyEntitled;
use App\Listeners\ApplyConnectEvent;
use App\Models\PulseEntity;
use App\Models\PulseEntityMember;
use App\Models\PulseOffer;
use App\Models\PulsePost;
use App\Models\Team;
use App\Models\User;
use App\Sso\PulseProvisioner;
use Dot\Connect\Events\ConnectEventReceived;
use Dot\Connect\Http\Middleware\ReportBusinessChoice;
use Dot\Connect\Tests\Support\FakeHub;
use Dot\SsoClient\Tests\Support\FakeIdp;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Mechanisms\PersistentMiddleware\PersistentMiddleware;
use Tests\Feature\Business\BusinessTestCase;

/**
 * R-81: with Dot Connect on, a person's companies and roles in Dot.Pulse follow InfoDot when they sign in centrally,
 * and InfoDot's changes arrive as events that make this app ask InfoDot again. Joining and leaving both go through
 * the sync the older sign-in uses (SyncTeamsFromInfoDot), so a company is left exactly one way and its owner never is.
 *
 * Dot.Pulse is used by people as themselves, and a business page is run by the page's own people (page roles), not
 * by company membership. So no page or request follows during a session: the Floor, posts, lines, notifications,
 * business pages and public pages never do any Connect work, whoever is signed in. Nothing anyone has published, no
 * page role, line, message, follow or notification changes when someone leaves a company. With Connect off (the
 * default) nothing is read and nothing changes.
 */
class ConnectBusinessContextTest extends BusinessTestCase
{
    private const PERSON = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const COLLEAGUE = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';

    private const ACME = '11111111-1111-4111-8111-111111111111';

    private const GLOBEX = '22222222-2222-4222-8222-222222222222';

    /** The only tables a change of company may touch. Every other table is compared before and after. */
    private const COMPANY_TABLES = ['teams', 'team_user', 'users', 'dotconnect_events', 'migrations', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs'];

    private FakeHub $hub;

    private FakeIdp $idp;

    /** A person whose account is linked to InfoDot, with their own workspace and a finished welcome flow. */
    private User $user;

    /** @var list<string> every statement that changed the database while counting */
    private array $writes = [];

    private bool $counting = false;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Mail::fake();

        $this->hub = (new FakeHub)->install();
        $this->idp = (new FakeIdp)->install();
        // Anything else this app asks another host gets no answer, and nothing leaves the machine.
        Http::fake(['*' => Http::response('', 503)]);

        config([
            // The older company check is not what is tested here.
            'ecosystem.infodot.entitlement_check' => false,
            'ecosystem.infodot.platform' => 'pulse',
            'ecosystem.infodot.secret' => Str::random(40),
            'ecosystem.infodot.redeem_url' => 'https://infodot.test/api/ecosystem/redeem',
            'dotsso.provisioner' => PulseProvisioner::class,
            'dotsso.enabled' => false,
            'dotconnect.enabled' => true,
            'dotconnect.platform' => 'pulse',
            'dotconnect.hub' => FakeHub::URL,
            'dotconnect.secret' => Str::random(40),
        ]);

        DB::listen(function ($query): void {
            if ($this->counting && preg_match('/^\s*(insert|update|delete)\b/i', $query->sql) === 1) {
                $this->writes[] = $query->sql;
            }
        });

        $this->user = $this->linked(self::PERSON, 'Ada Lovelace-Connect');
    }

    // ---- helpers ---------------------------------------------------------------------------------

    /** A person with their own workspace, open, whose account is linked to InfoDot. */
    private function linked(string $uuid, string $name = 'Someone Linked'): User
    {
        $user = $this->person(['name' => $name]);
        $user->forceFill(['infodot_user_uuid' => $uuid])->save();
        $own = Team::forceCreate(['user_id' => $user->id, 'name' => 'Own', 'personal_team' => true]);
        $user->forceFill(['current_team_id' => $own->id])->save();

        return $user->fresh();
    }

    /**
     * One company in InfoDot's answer about a person.
     *
     * @return array<string, mixed>
     */
    private function listed(string $uuid, string $name, string $role, bool $allowed = true, bool $personal = false): array
    {
        return [
            'uuid' => $uuid, 'name' => $name, 'personal' => $personal, 'role' => $role, 'infodot_role' => $role === 'editor' ? 'member' : $role,
            'access' => ['allowed' => $allowed, 'reason' => $allowed ? null : 'not_activated'],
        ];
    }

    /**
     * What InfoDot says about a person from now on.
     *
     * @param  list<array<string, mixed>>  $companies
     */
    private function infodotSays(array $companies, ?string $active = null, string $status = 'active', string $person = self::PERSON): void
    {
        $this->hub->people[$person] = [
            'contract' => 1,
            'platform' => 'pulse',
            'person' => ['uuid' => $person, 'status' => $status, 'name' => 'Ada'],
            'active_company_uuid' => $active,
            'companies' => $status === 'active' ? $companies : [],
        ];
    }

    /** A company that exists here and is owned by someone else. */
    private function existing(string $uuid, string $name): Team
    {
        return Team::forceCreate(['user_id' => $this->person()->id, 'name' => $name, 'personal_team' => false, 'infodot_team_uuid' => $uuid]);
    }

    /** A company that already exists here, owned by someone else, with the person in it. */
    private function memberOf(string $uuid, string $name, string $role = 'editor', ?User $member = null): Team
    {
        $team = $this->existing($uuid, $name);
        $team->users()->attach(($member ?? $this->user)->id, ['role' => $role]);

        return $team;
    }

    private function teamRole(Team $team, ?User $user = null): ?string
    {
        return DB::table('team_user')->where('team_id', $team->id)->where('user_id', ($user ?? $this->user)->id)->value('role');
    }

    /** The hook the central sign-in runs once a person has been signed in. */
    private function afterSignIn(?User $user = null): void
    {
        $user ??= $this->user->fresh();

        app(PulseProvisioner::class)->afterSignIn($user, ['sub' => (string) $user->infodot_user_uuid, 'email' => $user->email]);
    }

    /** A whole central sign-in, from this app to InfoDot and back, as a browser makes it. */
    private function signInVia(array $claims): TestResponse
    {
        config(['dotsso.enabled' => true]);

        $response = $this->get('/sso/login')->assertRedirect();
        $authorize = FakeIdp::authorizeParams($response->headers->get('Location'));
        $code = $this->idp->approve($authorize, $claims);

        return $this->get('/sso/callback?'.http_build_query(['code' => $code, 'state' => $authorize['state']]));
    }

    /**
     * Everything this app holds apart from companies and their memberships, one hash per table: posts, comments,
     * communities, business pages and their people, offers, roles, lines, messages, follows, notifications and the
     * rest. Rows are put in order here, by their own content: not every table has an id column, and nothing here
     * depends on the database's own order.
     *
     * @return array<string, string>
     */
    private function books(): array
    {
        $state = [];

        foreach (Schema::getTables() as $table) {
            $name = (string) $table['name'];

            if (in_array($name, self::COMPANY_TABLES, true)) {
                continue;
            }

            $rows = DB::table($name)->get()->map(fn (object $row): string => (string) json_encode($row))->sort()->values()->all();
            $state[$name] = count($rows).':'.hash('sha256', (string) json_encode($rows));
        }

        return $state;
    }

    /**
     * Every account as it stands, less the two things a change of company may touch on the person it is about (their
     * current team and when the row was last saved). Everyone else's row is whole.
     *
     * @return list<string>
     */
    private function accounts(User $about): array
    {
        return DB::table('users')->get()->map(function (object $row) use ($about): string {
            $row = (array) $row;

            if ((int) $row['id'] === (int) $about->id) {
                unset($row['current_team_id'], $row['updated_at']);
            }

            return (string) json_encode($row);
        })->sort()->values()->all();
    }

    /**
     * Every Dot Connect cache key read or written while $work ran.
     *
     * @return list<string>
     */
    private function connectCacheKeys(callable $work): array
    {
        $keys = [];
        $note = function ($event) use (&$keys): void {
            if (str_starts_with($event->key, 'dotconnect:')) {
                $keys[] = $event->key;
            }
        };
        Event::listen([CacheHit::class, CacheMissed::class, KeyWritten::class], $note);
        $work();

        return $keys;
    }

    /** @param  array<string, mixed>  $data */
    private function deliverEvent(string $type, ?string $company, ?string $person, array $data = [], ?string $id = null): TestResponse
    {
        return $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->hub->pass(['aud' => 'pulse']), 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', [
                'id' => $id ?? (string) Str::uuid(), 'type' => $type, 'version' => 1, 'sequence' => (int) (microtime(true) * 1_000_000),
                'company_uuid' => $company, 'person_uuid' => $person, 'occurred_at' => now()->toIso8601String(), 'data' => $data,
            ]);
    }

    /** @return list<string> every statement that changed the database while $work ran */
    private function writesDuring(callable $work): array
    {
        $this->writes = [];
        $this->counting = true;
        $work();
        $this->counting = false;

        return $this->writes;
    }

    /** @return list<string> the statements that removed a membership row while $work ran */
    private function membershipRemovals(callable $work): array
    {
        return array_values(array_filter($this->writesDuring($work), fn (string $sql) => preg_match('/^\s*delete from ["`]team_user["`]/i', $sql) === 1));
    }

    /** The sync, counted: how many times anything asked it to change a membership. */
    private function countSyncCalls(int &$calls): void
    {
        $sync = app(SyncTeamsFromInfoDot::class);
        $this->app->bind(SyncTeamsFromInfoDot::class, function () use (&$calls, $sync) {
            return new class($calls, $sync) extends SyncTeamsFromInfoDot
            {
                public function __construct(private int &$calls, private SyncTeamsFromInfoDot $real) {}

                public function __invoke(User $user, array $identity, bool $followActive = true): void
                {
                    $this->calls++;
                    ($this->real)($user, $identity, $followActive);
                }
            };
        });
    }

    // ---- off by default --------------------------------------------------------------------------

    public function test_the_switch_is_off_by_default_and_pulse_names_itself_as_it_already_does_with_infodot(): void
    {
        $shipped = require base_path('packages/dot-connect/config/dotconnect.php');
        $own = require config_path('dotconnect.php');

        $this->assertFalse($shipped['enabled']);
        $this->assertArrayNotHasKey('enabled', $own);
        $this->assertSame('pulse', $own['platform']);
        $this->assertSame('pulse', (require config_path('ecosystem.php'))['infodot']['platform']);
        $this->assertStringContainsString('DOTCONNECT_ENABLED=false', (string) file_get_contents(base_path('.env.example')));
        // The package's own default stands: the one route that reports the business chosen here is Jetstream's company switch.
        $this->assertSame(['current-team.update'], (array) config('dotconnect.business_choice.routes', []));
    }

    public function test_with_connect_off_infodot_is_never_asked_and_events_are_not_received(): void
    {
        config(['dotconnect.enabled' => false]);
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([], null, 'suspended');

        $keys = $this->connectCacheKeys(function () use ($team): void {
            $this->actingAs($this->user->fresh())->get(route('floor'))->assertOk();
            $this->deliverEvent('member.removed', self::ACME, self::PERSON)->assertNotFound();
            $this->deliverEvent('company.updated', self::ACME, null, ['name' => 'Renamed'])->assertNotFound();
            $this->assertSame('Acme', $team->fresh()->name);
        });

        $this->assertSame([], $keys);
        $this->assertSame([], $this->hub->requests);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertFalse(Cache::has(FollowInfoDotContext::appliedKey($this->user)));
        $this->assertSame(0, DB::table('dotconnect_events')->count());
    }

    public function test_with_connect_off_the_central_sign_in_reads_no_context_and_joins_no_company(): void
    {
        config(['dotconnect.enabled' => false]);
        $this->existing(self::ACME, 'Acme');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'admin')], self::ACME);
        $before = $this->user->fresh()->getAttributes();

        $keys = $this->connectCacheKeys(function (): void {
            $this->writesDuring(fn () => $this->afterSignIn());
        });

        $this->assertSame([], $keys);
        $this->assertSame([], $this->hub->requests);
        $this->assertSame(0, $this->user->fresh()->teams()->count());
        // As before this change: for a person with a profile and no page, the sign-in hook writes nothing at all.
        $this->assertSame([], $this->writes);
        $this->assertSame($before, $this->user->fresh()->getAttributes());
    }

    public function test_with_connect_off_a_whole_central_sign_in_is_as_it_was(): void
    {
        config(['dotconnect.enabled' => false]);
        $acme = $this->existing(self::ACME, 'Acme');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')], self::ACME);
        $workspace = $this->user->current_team_id;

        $this->signInVia(['sub' => self::PERSON, 'email' => $this->user->email])->assertRedirect();

        $this->assertAuthenticatedAs($this->user);
        $this->assertSame([], $this->hub->requests);
        $this->assertNull($this->teamRole($acme));
        $this->assertSame($workspace, $this->user->fresh()->current_team_id);
        $this->assertNull(session(EnsureCompanyEntitled::PERSONAL));
    }

    // ---- where it runs, and where it never does ---------------------------------------------------

    public function test_no_request_middleware_follows_and_no_route_or_group_carries_one(): void
    {
        $this->assertFalse(class_exists('App\\Http\\Middleware\\FollowBusinessContext'), 'Company membership opens no page in Dot.Pulse: there is no in-session follow.');

        // The package adds one thing to the web group, its own report of the company chosen in the switcher. This app adds nothing.
        $web = Route::getMiddlewareGroups()['web'];
        $this->assertSame([ReportBusinessChoice::class], array_values(array_filter($web, fn ($m) => is_string($m) && str_contains($m, 'Connect'))));

        $app = collect(Route::getRoutes()->getRoutes())
            ->flatMap(fn (RoutingRoute $route) => Route::gatherRouteMiddleware($route))
            ->filter(fn ($m) => is_string($m) && (str_contains($m, 'FollowBusinessContext') || str_contains($m, 'FollowInfoDot')))
            ->unique()->values()->all();
        $this->assertSame([], $app);

        // Livewire carries the company check with it, as before, and nothing of Connect's.
        $persistent = app(PersistentMiddleware::class)->getPersistentMiddleware();
        $this->assertContains(EnsureCompanyEntitled::class, $persistent);
        $this->assertSame([], array_values(array_filter($persistent, fn ($m) => str_contains((string) $m, 'Connect') || str_contains((string) $m, 'Follow'))));

        // The only routes that speak Connect are the package's own, server to server.
        $connect = collect(Route::getRoutes()->getRoutes())->filter(fn (RoutingRoute $r) => str_starts_with((string) $r->getName(), 'dotconnect.'))
            ->map(fn (RoutingRoute $r) => $r->uri())->sort()->values()->all();
        $this->assertSame(['api/connect/v1/events', 'api/connect/v1/health', 'api/connect/v1/open', 'api/connect/v1/records', 'api/connect/v1/summary'], $connect);
    }

    public function test_no_page_does_any_connect_work_even_for_someone_infodot_has_suspended(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($team);
        $page = $this->page($this->user, ['name' => 'Ada Plumbing Works']);
        $post = PulsePost::factory()->create(['user_id' => $this->user->id]);
        $this->infodotSays([], null, 'suspended');

        $pages = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RoutingRoute $r) => in_array('GET', $r->methods(), true) && ! str_contains($r->uri(), '{'))
            ->reject(fn (RoutingRoute $r) => str_starts_with($r->uri(), 'api/connect/') || str_starts_with($r->uri(), '_boost') || str_starts_with($r->uri(), 'sso/')
                || str_starts_with($r->uri(), 'dev/') || str_starts_with($r->uri(), 'livewire/') || in_array($r->uri(), ['up', 'me/privacy/export'], true)
                // The welcome flow is for people who have not finished it; it is opened below as such a person.
                || $r->uri() === 'welcome-in')
            ->map(fn (RoutingRoute $r) => $r->uri())->unique()->values()
            // The pages a person acts for a business on, a post, a profile, the public page and the badge poll.
            ->merge(['b/'.$page->slug, 'b/'.$page->slug.'/manage', 'b/'.$page->slug.'/manage/page', 'b/'.$page->slug.'/manage/offers', 'b/'.$page->slug.'/manage/roles',
                'b/'.$page->slug.'/manage/team', 'b/'.$page->slug.'/manage/lines', 'b/'.$page->slug.'/manage/verify', 'posts/'.$post->id, 'u/'.$this->user->id]);
        foreach (['floor', 'trade', 'search', 'saved', 'lines', 'community', 'me/profile', 'me/notifications', 'me/privacy', 'business/new', 'api/pulse/pulse-check', '/'] as $expected) {
            $this->assertContains($expected, $pages->all(), "the sweep must cover /{$expected}");
        }

        $keys = $this->connectCacheKeys(function () use ($pages): void {
            foreach ($pages as $uri) {
                $status = $this->actingAs($this->user->fresh())->get('/'.ltrim($uri, '/'))->getStatusCode();
                // The watchdog's page answers 503 when no heartbeat has been written, as here.
                $this->assertLessThan($uri === 'health/status' ? 504 : 500, $status, "GET /{$uri} failed");
                $this->assertTrue(Auth::guard('web')->check(), "signed out by GET /{$uri}");
            }
        });

        $this->assertSame([], $keys);
        $this->assertSame([], $this->hub->requests);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertSame($team->id, $this->user->fresh()->current_team_id);
    }

    public function test_the_welcome_flow_does_no_connect_work(): void
    {
        $newcomer = $this->linked(self::COLLEAGUE, 'New Comer');
        DB::table('pulse_profiles')->where('user_id', $newcomer->id)->update(['onboarded_at' => null, 'age_confirmed_at' => null]);
        $this->infodotSays([], null, 'suspended', self::COLLEAGUE);

        $keys = $this->connectCacheKeys(function () use ($newcomer): void {
            $this->actingAs($newcomer)->get(route('onboarding'))->assertOk();
        });

        $this->assertSame([], $keys);
        $this->assertSame([], $this->hub->requests);
        $this->assertAuthenticatedAs($newcomer);
    }

    public function test_a_signed_out_visitor_on_the_public_pages_does_no_connect_work(): void
    {
        $page = $this->page($this->user, ['name' => 'Ada Plumbing Works']);
        $this->infodotSays([], null, 'suspended');

        $keys = $this->connectCacheKeys(function () use ($page): void {
            $this->get('/')->assertOk();
            $this->get('/b/'.$page->slug)->assertOk();
            $this->get('/login')->assertOk();
            $this->get('/floor')->assertRedirect(route('login'));
        });

        $this->assertSame([], $keys);
        $this->assertSame([], $this->hub->requests);
    }

    // ---- at sign-in ------------------------------------------------------------------------------

    public function test_at_sign_in_the_person_joins_the_companies_infodot_lists_and_opens_in_the_one_they_are_working_in(): void
    {
        $acme = $this->existing(self::ACME, 'Acme');
        $globex = $this->existing(self::GLOBEX, 'Globex');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor'), $this->listed(self::GLOBEX, 'Globex', 'admin')], self::GLOBEX);

        $this->afterSignIn();

        $this->assertSame('editor', $this->teamRole($acme));
        $this->assertSame('admin', $this->teamRole($globex));
        $this->assertSame($globex->id, $this->user->fresh()->current_team_id);
    }

    public function test_a_whole_central_sign_in_joins_the_companies_once_the_person_is_signed_in(): void
    {
        $acme = $this->existing(self::ACME, 'Acme');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')], self::ACME);

        $this->signInVia(['sub' => self::PERSON, 'email' => $this->user->email])->assertRedirect();

        $this->assertAuthenticatedAs($this->user);
        $this->assertSame('editor', $this->teamRole($acme));
        $this->assertSame($acme->id, $this->user->fresh()->current_team_id);
        $this->assertSame(1, $this->hub->hits['context']);
    }

    public function test_the_entitlement_decision_at_sign_in_is_made_on_the_companies_just_joined(): void
    {
        // With the older check on, the sign-in asks InfoDot's read endpoint about every company the person holds here.
        // The follow runs first, so the company joined a moment ago is one of them.
        config(['ecosystem.infodot.entitlement_check' => true]);
        $acme = $this->existing(self::ACME, 'Acme');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')], self::ACME);

        $this->signInVia(['sub' => self::PERSON, 'email' => $this->user->email])->assertRedirect();

        $this->assertSame('editor', $this->teamRole($acme));
        Http::assertSent(fn ($request) => str_contains($request->url(), '/api/ecosystem/companies/'.self::ACME.'/platforms'));
        // That endpoint gave no answer here, so the personal workspace stays closed, as it always does without one.
        $this->assertFalse(session(EnsureCompanyEntitled::PERSONAL));
    }

    public function test_a_company_the_person_owns_in_infodot_is_created_here_and_an_ordinary_member_never_creates_one(): void
    {
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'owner'), $this->listed(self::GLOBEX, 'Globex', 'editor')], self::ACME);

        $this->afterSignIn();

        $acme = Team::where('infodot_team_uuid', self::ACME)->firstOrFail();
        $this->assertSame($this->user->id, $acme->user_id);
        $this->assertSame($acme->id, $this->user->fresh()->current_team_id);
        $this->assertSame(0, Team::where('infodot_team_uuid', self::GLOBEX)->count());
    }

    public function test_a_company_that_may_not_use_pulse_is_not_created_and_keeps_its_members_where_they_are(): void
    {
        $globex = $this->memberOf(self::GLOBEX, 'Globex', 'admin');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'owner', allowed: false), $this->listed(self::GLOBEX, 'Globex', 'editor', allowed: false)], self::ACME);

        $this->afterSignIn();

        $this->assertSame(0, Team::where('infodot_team_uuid', self::ACME)->count());
        $this->assertSame('admin', $this->teamRole($globex));
    }

    public function test_at_sign_in_the_answer_is_applied_even_when_it_is_the_one_applied_last(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')], self::ACME);
        $this->deliverEvent('member.added', self::ACME, self::PERSON)->assertOk();
        $this->assertNotSame($acme->id, $this->user->fresh()->current_team_id);

        $this->afterSignIn();

        $this->assertSame($acme->id, $this->user->fresh()->current_team_id);
    }

    public function test_sign_in_still_completes_when_infodot_cannot_be_asked(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->hub->down = true;
        $warnings = 0;
        Log::listen(function ($logged) use (&$warnings): void {
            $warnings += $logged->level === 'warning' && $logged->message === 'Dot Connect: the business context could not be read at sign-in.' ? 1 : 0;
        });

        $this->signInVia(['sub' => self::PERSON, 'email' => $this->user->email])->assertRedirect();

        $this->assertAuthenticatedAs($this->user);
        $this->assertSame(1, $warnings);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->get(route('floor'))->assertOk();
    }

    public function test_someone_infodot_has_suspended_or_does_not_know_is_left_exactly_as_they_are_at_sign_in(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($team);

        $this->infodotSays([], null, 'suspended');
        $suspended = $this->writesDuring(fn () => $this->afterSignIn());

        unset($this->hub->people[self::PERSON]);
        Cache::flush();
        $unknown = $this->writesDuring(fn () => $this->afterSignIn());

        $this->assertSame([[], []], [$suspended, $unknown]);
        $this->assertSame('editor', $this->teamRole($team));
        $this->assertSame($team->id, $this->user->fresh()->current_team_id);
    }

    public function test_an_account_not_linked_to_infodot_is_left_alone(): void
    {
        $local = $this->person();
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'owner')], self::ACME);

        $keys = $this->connectCacheKeys(fn () => app(PulseProvisioner::class)->afterSignIn($local, ['sub' => self::PERSON]));

        $this->assertSame([], $keys);
        $this->assertSame([], $this->hub->requests);
        $this->assertSame(0, Team::where('infodot_team_uuid', self::ACME)->count());
    }

    // ---- events from InfoDot ---------------------------------------------------------------------

    public function test_an_event_is_applied_once(): void
    {
        $listeners = Event::getRawListeners()[ConnectEventReceived::class] ?? [];

        $this->assertSame([ApplyConnectEvent::class.'@handle'], $listeners);
    }

    public function test_a_removal_event_asks_infodot_now_and_the_person_leaves_at_once_without_being_signed_out(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($team);
        $this->infodotSays([]);

        $this->deliverEvent('member.removed', self::ACME, self::PERSON)->assertOk()->assertExactJson(['status' => 'accepted']);

        $person = $this->user->fresh();
        $this->assertFalse($person->belongsToTeam($team));
        $this->assertNull($person->current_team_id);
        $this->assertTrue($person->currentTeam->personal_team);
        // Their own session goes on in their own workspace.
        $this->flushHeaders()->actingAs($person)->get(route('floor'))->assertOk();
        $this->assertAuthenticatedAs($person);
    }

    public function test_a_removal_goes_through_the_sign_in_syncs_own_revocation_exactly_once(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');
        $globex = $this->memberOf(self::GLOBEX, 'Globex');
        $colleague = $this->person();
        $acme->users()->attach($colleague->id, ['role' => 'editor']);
        $this->infodotSays([$this->listed(self::GLOBEX, 'Globex', 'editor')]);
        $calls = 0;
        $this->countSyncCalls($calls);
        $id = (string) Str::uuid();

        $removals = $this->membershipRemovals(function () use ($id): void {
            $this->deliverEvent('member.removed', self::ACME, self::PERSON, id: $id)->assertOk()->assertExactJson(['status' => 'accepted']);
            $this->deliverEvent('member.removed', self::ACME, self::PERSON, id: $id)->assertOk()->assertExactJson(['status' => 'duplicate']);
            // The same change under a new id (InfoDot sent it again after a failure it only thought it had).
            $this->deliverEvent('member.removed', self::ACME, self::PERSON)->assertOk();
        });

        $this->assertSame(1, $calls);
        $this->assertCount(1, $removals);
        $this->assertFalse($this->user->fresh()->belongsToTeam($acme));
        $this->assertTrue($this->user->fresh()->belongsToTeam($globex));
        // Nothing but the one membership goes: the company, its link to InfoDot and its other people stay.
        $this->assertSame(self::ACME, $acme->fresh()->infodot_team_uuid);
        $this->assertSame('editor', $this->teamRole($acme, $colleague));
        $this->assertSame(1, DB::table('dotconnect_events')->where('event_id', $id)->count());
    }

    public function test_an_unchanged_answer_writes_nothing_but_the_events_own_record(): void
    {
        $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')]);
        $this->deliverEvent('member.role_changed', self::ACME, self::PERSON)->assertOk();
        $before = $this->user->fresh()->getAttributes();

        $writes = $this->writesDuring(fn () => $this->deliverEvent('member.role_changed', self::ACME, self::PERSON)->assertOk()->assertExactJson(['status' => 'accepted']));

        $this->assertCount(1, $writes);
        $this->assertStringContainsString('dotconnect_events', $writes[0]);
        $this->assertSame($before, $this->user->fresh()->getAttributes());
    }

    public function test_a_removal_event_infodot_does_not_bear_out_removes_nobody(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')]);

        $this->deliverEvent('member.removed', self::ACME, self::PERSON)->assertOk();

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    public function test_a_company_the_person_owns_here_is_never_left(): void
    {
        $team = Team::forceCreate(['user_id' => $this->user->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->user->switchTeam($team);
        $this->infodotSays([]);
        // The sync's own words for it: the existing path was taken, and it refused.
        $refusals = [];
        Log::listen(function ($logged) use (&$refusals): void {
            if ($logged->message === 'InfoDot no longer lists a company this person owns locally.') {
                $refusals[] = $logged->context;
            }
        });

        $removals = $this->membershipRemovals(function (): void {
            $this->deliverEvent('member.removed', self::ACME, self::PERSON)->assertOk();
            $this->afterSignIn();
        });

        $this->assertSame([], $removals);
        $this->assertSame(['team_id' => $team->id, 'user_id' => $this->user->id], $refusals[0]);
        $this->assertSame($this->user->id, $team->fresh()->user_id);
        $this->assertTrue($this->user->fresh()->ownsTeam($team->fresh()));
        $this->assertSame($team->id, $this->user->fresh()->current_team_id);
    }

    public function test_an_event_about_a_suspended_person_changes_nothing_and_ends_no_session(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([], null, 'suspended');

        $this->deliverEvent('member.removed', self::ACME, self::PERSON)->assertOk();

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->flushHeaders()->actingAs($this->user->fresh())->get(route('floor'))->assertOk();
    }

    public function test_an_added_or_role_change_event_is_followed_at_once_and_the_person_stays_where_they_are_working(): void
    {
        $team = $this->existing(self::ACME, 'Acme');
        $workspace = $this->user->fresh()->current_team_id;

        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')], self::ACME);
        $this->deliverEvent('member.added', self::ACME, self::PERSON, ['role' => 'editor'])->assertOk();
        $this->assertSame('editor', $this->teamRole($team));

        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'admin')], self::ACME);
        $this->deliverEvent('member.role_changed', self::ACME, self::PERSON, ['role' => 'admin'])->assertOk();
        $this->assertSame('admin', $this->teamRole($team));

        // A role this app does not have becomes the least it has.
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'auditor')], self::ACME);
        $this->deliverEvent('member.role_changed', self::ACME, self::PERSON, ['role' => 'auditor'])->assertOk();
        $this->assertSame('editor', $this->teamRole($team));

        $this->assertSame($workspace, $this->user->fresh()->current_team_id);
    }

    public function test_an_event_that_cannot_be_checked_with_infodot_is_refused_so_it_is_sent_again(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $jwt = $this->hub->pass(['aud' => 'pulse']);
        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$jwt, 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => (string) Str::uuid(), 'type' => 'company.updated', 'version' => 1, 'sequence' => 1, 'company_uuid' => self::GLOBEX, 'occurred_at' => now()->toIso8601String()])
            ->assertOk(); // the signing key is now held

        $this->hub->down = true;
        $id = (string) Str::uuid();
        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$jwt, 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => $id, 'type' => 'member.removed', 'version' => 1, 'sequence' => 2, 'company_uuid' => self::ACME, 'person_uuid' => self::PERSON, 'occurred_at' => now()->toIso8601String()])
            ->assertStatus(500);

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertDatabaseMissing('dotconnect_events', ['event_id' => $id]);
    }

    public function test_a_renamed_company_arrives_as_an_event(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');

        $this->deliverEvent('company.updated', self::ACME, null, ['name' => 'Acme Holdings', 'changed' => ['name']])->assertOk();

        $this->assertSame('Acme Holdings', $team->fresh()->name);
    }

    public function test_an_event_about_a_company_or_person_unknown_here_or_a_closed_company_changes_nothing(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->page($this->user, ['name' => 'Ada Plumbing Works']);
        $books = $this->books();
        $accounts = $this->accounts($this->user);

        $this->deliverEvent('member.removed', self::ACME, 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb')->assertOk();
        $this->deliverEvent('company.updated', self::GLOBEX, null, ['name' => 'Globex'])->assertOk();
        $this->deliverEvent('company.closed', self::ACME, null)->assertOk();

        $this->assertSame('editor', $this->teamRole($team));
        $this->assertSame(self::ACME, $team->fresh()->infodot_team_uuid);
        $this->assertSame(0, Team::where('infodot_team_uuid', self::GLOBEX)->count());
        $this->assertSame($books, $this->books());
        $this->assertSame($accounts, $this->accounts($this->user));
    }

    public function test_only_infodot_may_deliver_events(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);

        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->hub->pass(['aud' => 'pulse', 'azp' => 'files']), 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => (string) Str::uuid(), 'type' => 'member.removed', 'version' => 1, 'sequence' => 1, 'company_uuid' => self::ACME, 'person_uuid' => self::PERSON, 'occurred_at' => now()->toIso8601String()])
            ->assertForbidden();
        $this->flushHeaders()->postJson('/api/connect/v1/events', [])->assertUnauthorized();

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    // ---- what leaving a company leaves alone ------------------------------------------------------

    public function test_someone_who_leaves_a_company_keeps_everything_they_and_the_business_published_and_their_page_role(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme', 'admin');
        $this->user->switchTeam($team);
        // A business page owned by a colleague and linked to the company; the person is an admin of the PAGE.
        $owner = $this->linked(self::COLLEAGUE, 'Page Owner');
        $team->users()->attach($owner->id, ['role' => 'admin']);
        $page = $this->page($owner, ['name' => 'Acme Plumbing Works', 'infodot_business_ref' => self::ACME, 'verification_status' => 'infodot_member']);
        $seat = PulseEntityMember::create(['entity_id' => $page->id, 'user_id' => $this->user->id, 'role' => 'admin']);
        $offer = PulseOffer::factory()->create(['entity_id' => $page->id, 'created_by' => $this->user->id]);
        $asBusiness = PulsePost::factory()->create(['user_id' => $this->user->id, 'team_id' => $team->id, 'entity_id' => $page->id]);
        $own = PulsePost::factory()->create(['user_id' => $this->user->id, 'team_id' => $team->id]);
        $this->infodotSays([]);
        $books = $this->books();
        $accounts = $this->accounts($this->user);

        $removals = $this->membershipRemovals(fn () => $this->deliverEvent('member.removed', self::ACME, self::PERSON)->assertOk()->assertExactJson(['status' => 'accepted']));

        $this->assertCount(1, $removals);
        $this->assertNull($this->teamRole($team));
        $this->assertNull($this->user->fresh()->current_team_id);
        // Every other table, row for row: posts, comments, pages, page roles, offers, lines, follows, notifications, audit.
        $this->assertSame($books, $this->books());
        // Every account but the person's is whole, and theirs differs only in the company they are working in.
        $this->assertSame($accounts, $this->accounts($this->user));
        $this->assertSame([$this->user->id, $team->id, $page->id], [$asBusiness->fresh()->user_id, $asBusiness->fresh()->team_id, $asBusiness->fresh()->entity_id]);
        $this->assertSame([$this->user->id, $team->id], [$own->fresh()->user_id, $own->fresh()->team_id]);
        $this->assertSame($this->user->id, $offer->fresh()->created_by);
        $this->assertSame('admin', $seat->fresh()->role);
        $this->assertSame([self::ACME, 'infodot_member'], [$page->fresh()->infodot_business_ref, $page->fresh()->verification_status]);
    }

    public function test_page_roles_are_separate_from_company_membership_so_a_removed_member_still_runs_the_page(): void
    {
        // Recorded as it is, for the owner to decide: acting for a business on Dot.Pulse is granted by the page's own
        // people, so leaving the company in InfoDot does not take a page role away. Nothing here changes that.
        $team = $this->memberOf(self::ACME, 'Acme', 'admin');
        $owner = $this->linked(self::COLLEAGUE, 'Page Owner');
        $page = $this->page($owner, ['name' => 'Acme Plumbing Works', 'infodot_business_ref' => self::ACME]);
        PulseEntityMember::create(['entity_id' => $page->id, 'user_id' => $this->user->id, 'role' => 'admin']);
        $this->infodotSays([]);

        $this->deliverEvent('member.removed', self::ACME, self::PERSON)->assertOk();

        $person = $this->user->fresh();
        $this->assertFalse($person->belongsToTeam($team));
        $this->assertSame('admin', PulseEntity::findOrFail($page->id)->memberRole($person));
        $this->flushHeaders()->actingAs($person)->get('/b/'.$page->slug.'/manage')->assertOk();
        $this->actingAs($person)->get('/b/'.$page->slug.'/manage/offers')->assertOk();
        $this->actingAs($person)->get('/b/'.$page->slug.'/manage/team')->assertOk();
    }

    public function test_a_linked_pages_infodot_status_is_re_read_at_the_next_sign_in_as_it_always_was_not_on_the_event(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme', 'admin');
        $page = $this->page($this->user, ['name' => 'Ada Plumbing Works', 'infodot_business_ref' => self::ACME, 'verification_status' => 'infodot_member']);
        $this->infodotSays([]);

        $this->deliverEvent('member.removed', self::ACME, self::PERSON)->assertOk();
        $this->assertNull($this->teamRole($team));
        $this->assertSame('infodot_member', $page->fresh()->verification_status);

        // The sign-in's own re-read (VerificationService::refreshForUser), unchanged: no owner or admin of the page is
        // in the company any more, so the page no longer says it is.
        $this->afterSignIn();
        $this->assertNotSame('infodot_member', $page->fresh()->verification_status);
        $this->assertSame(self::ACME, $page->fresh()->infodot_business_ref);
        $this->assertSame('owner', $page->fresh()->memberRole($this->user->fresh()));
    }

    public function test_a_person_in_no_company_signs_in_and_nothing_of_theirs_is_changed(): void
    {
        $this->infodotSays([]);
        PulsePost::factory()->create(['user_id' => $this->user->id]);
        $workspace = $this->user->fresh()->current_team_id;
        $books = $this->books();
        $accounts = $this->accounts($this->user);

        $this->afterSignIn();

        $this->assertSame($books, $this->books());
        $this->assertSame($accounts, $this->accounts($this->user));
        $this->assertSame($workspace, $this->user->fresh()->current_team_id);
        $this->assertSame(0, $this->user->fresh()->teams()->count());
    }

    public function test_nothing_about_the_person_but_their_infodot_id_is_sent_to_infodot(): void
    {
        $this->infodotSays([]);

        $this->afterSignIn();

        $this->assertNotSame([], $this->hub->requests);
        foreach ($this->hub->requests as $request) {
            $sent = $request->url().' '.$request->body();
            $this->assertStringNotContainsString($this->user->email, $sent);
            $this->assertStringNotContainsString(rawurlencode($this->user->name), $sent);
            $this->assertStringNotContainsString($this->user->name, $sent);
            $this->assertSame('', (string) parse_url($request->url(), PHP_URL_QUERY));
            $this->assertContains($request->method(), ['GET']);
        }
        $paths = array_values(array_unique(array_map(fn ($request) => (string) parse_url($request->url(), PHP_URL_PATH), $this->hub->requests)));
        $this->assertContains('/api/connect/v1/people/'.self::PERSON.'/context', $paths);
    }
}
