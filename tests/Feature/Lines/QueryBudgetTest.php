<?php

namespace Tests\Feature\Lines;

use App\Models\PulseEntity;
use App\Models\User;
use Database\Seeders\PulseDemoSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\KnowsTheDatabase;
use Tests\TestCase;

/**
 * EA-4 P-02: query budgets for the two pages the audit measured on the demo world. Before: /lines 33-47 queries with
 * the same membership lookup 12-16 times; /b/{slug} 51-71 with the page's stats computed three times. The bounds sit
 * a little above what the fix measured (22-33 and 25-33), so a regression that brings the repeats back fails.
 */
class QueryBudgetTest extends TestCase
{
    use KnowsTheDatabase;
    use RefreshDatabase;

    /** @return list<string> the SQL of every query one GET runs (after one warm-up request) */
    private function queriesFor(User $user, string $url): array
    {
        $this->flushSession(); // a new person: the session guard must not compare them with the last one's password hash
        $warm = $this->actingAs($user)->get($url);
        $this->assertSame(200, $warm->status(), $url.' -> '.$warm->headers->get('Location'));

        $sql = [];
        DB::listen(function (QueryExecuted $q) use (&$sql) {
            $sql[] = $q->sql;
        });
        $this->actingAs($user)->get($url)->assertOk();
        $this->app['events']->forget(QueryExecuted::class);

        return $sql;
    }

    public function test_the_lines_inbox_and_a_business_page_stay_inside_their_query_budgets(): void
    {
        $this->seed(PulseDemoSeeder::class);
        $page = PulseEntity::query()->orderBy('id')->firstOrFail();

        foreach (['naledi', 'ayesha', 'sandile'] as $key) {
            $user = User::query()->where('email', PulseDemoSeeder::email($key))->firstOrFail();

            $lines = $this->queriesFor($user, '/lines');
            $membership = array_filter($lines, fn ($s) => str_starts_with(self::plainSql($s), 'select "entity_id" from "pulse_entity_members" where "user_id"'));
            $this->assertLessThanOrEqual(1, count($membership), "{$key}: the pages they answer for are looked up once per request");
            $this->assertLessThanOrEqual(36, count($lines), "{$key}: /lines ran ".count($lines).' queries');

            $business = $this->queriesFor($user, '/b/'.$page->slug);
            $stats = array_filter($business, fn ($s) => str_contains(self::plainSql($s), 'from "pulse_conversations" where "entity_id" = ? and "status" not in (?)'));
            $this->assertLessThanOrEqual(5, count($stats), "{$key}: the page's stats are gathered once");
            $this->assertEmpty(array_filter($business, fn ($s) => str_contains($s, 'sqlite_master')), 'no schema lookups on a warm process');
            $this->assertLessThanOrEqual(38, count($business), "{$key}: /b/{slug} ran ".count($business).' queries');
        }
    }
}
