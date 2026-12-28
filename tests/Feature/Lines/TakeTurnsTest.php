<?php

namespace Tests\Feature\Lines;

use App\Models\PulseComment;
use App\Models\PulseConversation;
use App\Models\PulseQuote;
use App\Models\User;
use App\Services\CommentModeration;
use App\Services\Pulse\Discovery\Places\PlaceRepository;
use App\Services\Pulse\Lines\LineException;
use App\Services\Pulse\Lines\QuoteService;
use App\Support\TakeTurns;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\KnowsTheDatabase;
use Tests\Support\LinesFixtures;
use Tests\TestCase;

/** What holds when several people act at once. The real thing, six processes, is tests/fixtures/lines-race.php. */
class TakeTurnsTest extends TestCase
{
    use KnowsTheDatabase;
    use LinesFixtures;
    use RefreshDatabase;

    public function test_the_row_is_held_before_anything_else_happens(): void
    {
        $user = $this->person();
        DB::enableQueryLog();

        $answer = TakeTurns::on($user, function () use ($user) {
            $user->forceFill(['name' => 'Changed'])->save();

            return 'done';
        });

        $sql = collect(DB::getQueryLog())->pluck('query')->map(fn ($q) => self::plainSql($q));
        $this->assertSame('done', $answer);
        $this->assertStringStartsWith('select "id" from "users" where "users"."id" = ?', $sql[0]);
        $this->assertStringStartsWith('update "users"', $sql[1]);
        // SQLite lets one writer in at a time and has no words for this.
        $this->assertSame(! $this->onSqlite(), str_contains($sql[0], 'for update'));
    }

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
        } catch (RuntimeException) {
        }
        $this->assertSame(1, $tries);
    }

    public function test_a_comment_is_held_and_let_back_however_the_copy_in_hand_looks(): void
    {
        $comment = PulseComment::factory()->create();
        $moderation = app(CommentModeration::class);

        // As after a first try that was undone: the copy says it is hidden, the saved row does not.
        $comment->setRawAttributes(array_merge($comment->getAttributes(), ['deleted_at' => now()->toDateTimeString()]), true);
        $moderation->hold($comment);
        $this->assertSoftDeleted($comment);

        $this->assertTrue($moderation->approve($comment, $this->person()));
        $this->assertNotSoftDeleted($comment);
    }

    public function test_only_one_quote_of_a_request_is_ever_taken(): void
    {
        $quotes = app(QuoteService::class);
        $asker = $this->person();
        $pages = collect([1, 2, 3])->map(fn () => $this->page(null, ['contact_policy' => 'context']));
        $pages->each(fn ($page) => $this->offer($page));
        $quotes->request($asker, ['need' => $this->need($asker)->id], $pages->pluck('id')->all(), $this->card());

        $sent = PulseConversation::query()->where('initiator_id', $asker->id)->get()->map(fn (PulseConversation $c) => $quotes->respond(
            $this->responderOf($c->entity), $c, ['amount_cents' => 150000, 'earliest_date' => now()->addDays(2)->toDateString(), 'included' => 'Parts and labour', 'valid_until' => now()->addWeek()->toDateString()],
        ));
        $this->assertCount(3, $sent);

        $quotes->accept($asker, $sent[0]);
        try {
            // Read before the first was taken, as on a second open window.
            $quotes->accept($asker, $sent[1]);
            $this->fail('a second one was taken');
        } catch (LineException) {
        }

        $this->assertSame(1, PulseQuote::query()->where('status', PulseQuote::ACCEPTED)->count());
    }

    public function test_signs_that_mean_something_to_a_database_are_searched_as_typed(): void
    {
        $places = app(PlaceRepository::class);

        foreach (['!!', '%%', '__', '\\\\', "''"] as $typed) {
            $this->assertCount(0, $places->search($typed), $typed);
        }
    }

    public function test_replacing_a_record_in_the_audit_log_is_refused_too(): void
    {
        if ($this->onSqlite()) {
            $this->markTestSkipped('SQLite does not run the delete rule when a row is replaced.');
        }

        DB::table('pulse_audit_log')->insert(['action' => 'x', 'created_at' => now()]);
        $id = DB::table('pulse_audit_log')->max('id');

        $this->expectExceptionMessage('append only');
        DB::statement("replace into pulse_audit_log (id, action, created_at) values ({$id}, 'y', now())");
    }
}
