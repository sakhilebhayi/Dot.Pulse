<?php

namespace Tests\Feature\Lines;

use App\Models\PulseConversation;
use App\Models\PulseQuote;
use App\Models\User;
use App\Services\Pulse\Entities\EntityService;
use App\Services\Pulse\Lines\Doors;
use App\Services\Pulse\Lines\LineException;
use App\Services\Pulse\Lines\QuoteService;
use App\Support\TakeTurns;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\LinesFixtures;
use Tests\TestCase;

/**
 * Rules that must hold when several people act in the same moment. One writer is let in at a time, so a rule holds
 * when it is checked inside the same turn (transaction) as the change it allows.
 */
class TakeTurnsTest extends TestCase
{
    use LinesFixtures;
    use RefreshDatabase;

    public function test_a_change_that_fails_leaves_nothing_behind(): void
    {
        $user = $this->person();
        $name = $user->name;

        try {
            TakeTurns::on($user, function () use ($user) {
                User::whereKey($user->id)->update(['name' => 'Halfway']);
                throw new RuntimeException('no');
            });
            $this->fail('the failure is passed on');
        } catch (RuntimeException) {
        }

        $this->assertSame($name, $user->fresh()->name);
    }

    public function test_a_value_someone_else_just_took_is_tried_again_and_other_errors_are_not(): void
    {
        $taken = $this->person()->email;
        $tries = 0;

        $made = TakeTurns::withFreshValue(function () use (&$tries, $taken) {
            $tries++;

            return DB::transaction(fn () => User::factory()->create(['email' => $tries === 1 ? $taken : 'other@example.com']));
        });

        $this->assertSame([2, 'other@example.com'], [$tries, $made->email]);

        $tries = 0;
        try {
            TakeTurns::withFreshValue(function () use (&$tries) {
                $tries++;
                throw new RuntimeException('something else');
            });
            $this->fail('the failure is passed on');
        } catch (RuntimeException) {
        }
        $this->assertSame(1, $tries);
    }

    public function test_whether_a_page_keeps_an_owner_is_checked_in_the_same_turn_as_the_leaving(): void
    {
        $first = $this->person();
        $page = $this->page($first);
        $second = $this->person();
        app(EntityService::class)->addMember($first, $page, $second, 'owner');

        $this->assertCheckedInTurn('/^select .*from "pulse_entity_members" where .*"role" = /', fn () => app(EntityService::class)->removeMember($first, $page, $first));
        $this->assertSame([$second->id], $page->members()->where('role', 'owner')->pluck('user_id')->all());
    }

    public function test_the_limit_on_pages_is_checked_in_the_same_turn_as_the_making(): void
    {
        $user = $this->person();

        $this->assertCheckedInTurn('/^select count\(\*\) .*from "pulse_entities" where "created_by" = /', fn () => app(EntityService::class)->create($user, ['name' => 'Moyo Books', 'is_seller' => true]));
    }

    public function test_whether_a_door_is_open_is_checked_in_the_same_turn_as_the_opening(): void
    {
        $user = $this->person();

        $this->assertCheckedInTurn('/^select exists\(select \* from "pulse_doors"/', fn () => app(Doors::class)->open($user, 'Looking for a baker for Saturday', 'day'));
    }

    public function test_taking_one_quote_answers_the_others_in_the_same_turn(): void
    {
        $quotes = app(QuoteService::class);
        $asker = $this->person();
        $pages = collect([1, 2, 3])->map(fn () => $this->page(null, ['contact_policy' => 'context']))->each(fn ($page) => $this->offer($page));

        $this->assertCheckedInTurn('/^select .*from "pulse_conversations" where "initiator_id" = .*"kind" = /', fn () => $quotes->request($asker, ['need' => $this->need($asker)->id], $pages->pluck('id')->all(), $this->card()));

        $sent = PulseConversation::query()->where('initiator_id', $asker->id)->get()->map(fn (PulseConversation $c) => $quotes->respond(
            $this->responderOf($c->entity), $c, ['amount_cents' => 150000, 'earliest_date' => now()->addDays(2)->toDateString(), 'included' => 'Parts and labour', 'valid_until' => now()->addWeek()->toDateString()],
        ));

        $this->assertCheckedInTurn('/^select .*from "pulse_conversations" where "quote_group" = /', fn () => $quotes->accept($asker, $sent[0]));

        try {
            // Read before the first was taken, as in a second open window.
            $quotes->accept($asker, $sent[1]);
            $this->fail('a second one was taken');
        } catch (LineException) {
        }
        $this->assertSame(1, PulseQuote::query()->where('status', PulseQuote::ACCEPTED)->count());
    }

    /** The last time the rule is read, it is read inside a transaction of the change itself. */
    private function assertCheckedInTurn(string $rule, Closure $change): void
    {
        $outside = DB::transactionLevel();
        $levels = [];
        DB::listen(function (QueryExecuted $query) use ($rule, &$levels) {
            if (preg_match($rule, str_replace('`', '"', $query->sql)) === 1) {
                $levels[] = DB::transactionLevel();
            }
        });

        $change();

        $this->assertNotEmpty($levels, 'the rule is checked');
        $this->assertGreaterThan($outside, end($levels), 'the rule is checked in the turn of the change');
    }
}
