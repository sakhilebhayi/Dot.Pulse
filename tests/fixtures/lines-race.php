<?php

/*
 * Six processes use the same line, page, post or door at the same moment. Nobody may be answered with an unexpected error, nothing may happen twice,
 * no limit may be passed, and every counter must equal the rows it counts. It commits rows: never for a real database.
 */

use App\Models\Community;
use App\Models\PulseAuditEntry;
use App\Models\PulseConversation;
use App\Models\PulseDoor;
use App\Models\PulseEntity;
use App\Models\PulseEntityInvitation;
use App\Models\PulseEntityMember;
use App\Models\PulseKnockBudget;
use App\Models\PulseMessage;
use App\Models\PulsePost;
use App\Models\PulseQuote;
use App\Models\PulseReview;
use App\Models\User;
use App\Notifications\PulseNotice;
use App\Services\Pulse\Entities\EntityService;
use App\Services\Pulse\Entities\InvitationService;
use App\Services\Pulse\Lines\Doors;
use App\Services\Pulse\Lines\LineException;
use App\Services\Pulse\Lines\LineService;
use App\Services\Pulse\Lines\OutcomeService;
use App\Services\Pulse\Lines\QuoteService;
use App\Services\Pulse\Lines\ReviewService;
use App\Support\TakeTurns;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;
use Tests\Support\LinesFixtures;

require __DIR__.'/../../vendor/autoload.php';
(require __DIR__.'/../../bootstrap/app.php')->make(Kernel::class)->bootstrap();
// Laravel shows an error it was not expecting and then ends with success: here that has to count as a failure.
set_exception_handler(function (Throwable $e): void {
    fwrite(STDERR, 'FAIL '.$e::class.': '.$e->getMessage().' at '.$e->getFile().':'.$e->getLine()."\n");
    exit(1);
});

const HANDS = 6;
const GAP = 0.2;
// The script may run twice on one database: each round counts only its own.
define('ROUND', bin2hex(random_bytes(3)));
config([
    'pulse.lines.rate_limits' => [], 'pulse.lines.door_knock_cap' => 3, 'pulse.ring.max_pair_results' => 1000, 'pulse.entities.max_per_user' => 5,
    'mail.default' => 'array', 'queue.default' => 'sync', 'cache.default' => 'array', 'broadcasting.default' => 'null',
]);

$make = new class
{
    use LinesFixtures {
        person as public;
        page as public;
        member as public;
        need as public;
        offer as public;
        card as public;
        openLine as public;
    }
};

if (($argv[1] ?? '') === 'work') {
    $said = ['answers' => [], 'errors' => []];
    $who = fn (array $job): User => User::findOrFail($job['user']);
    $line = fn (array $job): PulseConversation => PulseConversation::findOrFail($job['line']);
    $slip = ['amount_cents' => 50000, 'earliest_date' => now()->addDays(2)->toDateString(), 'included' => 'Labour', 'valid_until' => now()->addDays(9)->toDateString()];
    foreach (json_decode((string) stream_get_contents(STDIN), true) as $job) {
        usleep((int) max(0, ($job['at'] - microtime(true)) * 1e6));
        try {
            $said['answers'][$job['part']][] = match ($job['do']) {
                'talk' => app(LineService::class)->send($who($job), $c = $line($job), 'Hello') && app(LineService::class)->markRead($who($job), $c) === null ? 'sent' : '',
                'knock' => app(LineService::class)->knock($who($job), ['user' => $job['to']], 'enquiry', $make->card())->status,
                'dm' => app(LineService::class)->open($who($job), User::findOrFail($job['to']))->status,
                'accept' => app(LineService::class)->accept($who($job), $line($job)) ?? 'accepted',
                'decline' => app(LineService::class)->decline($who($job), $line($job)) ?? 'declined',
                'door' => app(Doors::class)->knockOnDoor($who($job), PulseDoor::findOrFail($job['door']), $make->card())->status,
                'open door' => app(Doors::class)->open($who($job), 'Meet a plumber', 'week')->status,
                'propose' => app(OutcomeService::class)->propose($who($job), $line($job), 'lost') ?? 'proposed',
                'confirm' => app(OutcomeService::class)->confirm($who($job), $line($job)) ?? 'confirmed',
                'dispute' => app(OutcomeService::class)->dispute($who($job), $line($job)) ?? 'disputed',
                'review' => app(ReviewService::class)->submit($who($job), $line($job), ['rating' => 5, 'body' => 'Good work']) ? 'reviewed' : '',
                'ask' => count(app(QuoteService::class)->request($who($job), ['need' => $job['need']], $job['pages'], $make->card())).' asked',
                'quote' => app(QuoteService::class)->respond($who($job), $line($job), $slip)->status,
                'take' => app(QuoteService::class)->accept($who($job), PulseQuote::findOrFail($job['quote'])) ?? 'taken',
                'react' => PulsePost::findOrFail($job['post'])->toggleReaction($who($job), '👍') ? 'on' : 'off',
                'comment' => TakeTurns::on(PulsePost::findOrFail($job['post']), fn () => PulsePost::findOrFail($job['post'])->comments()->create(['user_id' => $job['user'], 'body' => 'Yes'])
                    && PulsePost::whereKey($job['post'])->increment('comments_count')) ? 'said' : '',
                'join' => Community::findOrFail($job['community'])->addMember($who($job)) ? 'joined' : 'already in',
                'follow' => app(EntityService::class)->follow($who($job), PulseEntity::findOrFail($job['page'])) ?? 'followed',
                'page' => app(EntityService::class)->create($who($job), ['name' => $job['name'], 'is_seller' => true]) ? 'made' : '',
                'invited' => app(InvitationService::class)->accept($who($job), $job['invitation']) ? 'in' : '',
                'leave' => app(EntityService::class)->removeMember($u = $who($job), PulseEntity::findOrFail($job['page']), $u) ?? 'left',
            };
        } catch (LineException|ValidationException|AuthorizationException $e) {
            $said['answers'][$job['part']][] = preg_replace('/ on \d.*| \d+ .*/', '', mb_substr($e->getMessage(), 0, 60));
        } catch (Throwable $e) {
            $said['errors'][] = $job['part'].': '.class_basename($e).' '.preg_replace(['/\d+/', '/\(Connection.*/s'], ['N', ''], mb_substr($e->getMessage(), 0, 200));
        }
    }
    echo "\nDID".json_encode($said);
    exit(0);
}

$six = fn (array $profile = ['contact_policy' => 'anyone']): array => array_map(fn () => $make->person($profile), range(1, HANDS));
$same = fn (array $job): array => array_fill(0, HANDS, $job);
$moments = [];
$add = function (string $part, array $jobs) use (&$moments): void {
    $moments[] = array_map(fn (array $job) => ['part' => $part] + $job, $jobs);
};
$anyone = ['contact_policy' => 'anyone'];
$requested = fn (User $a, User $b): PulseConversation => app(LineService::class)->knock($a, ['user' => $b->id], 'enquiry', $make->card());

$answeredLine = function (User $a, User $b) use ($make): PulseConversation {
    $c = $make->openLine($a, $b);
    app(LineService::class)->send($b, $c, 'Yes');

    return $c->refresh();
};

[$ann, $bob] = [$make->person($anyone), $make->person($anyone)];
$talk = $make->openLine($ann, $bob);
$said = PulseMessage::where('pulse_conversation_id', $talk->id)->count();
for ($i = 0; $i < 12; $i++) {
    $add('talk', array_map(fn (int $n) => ['do' => 'talk', 'line' => $talk->id, 'user' => $n % 2 ? $ann->id : $bob->id], range(1, HANDS)));
}

$knocks = $crossed = $lasts = $answered = $doors = $owners = $results = $reviews = $asks = $quotes = $takes = $liked = $pressed = $talked = $joined = $followed = $invited = $left = $dms = $rush = [];
for ($i = 0; $i < 6; $i++) {
    $knocks[] = $pair = [$make->person(), $make->person(['contact_policy' => 'requests'])];
    $add('one contacts the same person six times', $same(['do' => 'knock', 'user' => $pair[0]->id, 'to' => $pair[1]->id]));

    $crossed[] = $pair = [$make->person($anyone), $make->person($anyone)];
    $add('two contact each other', array_map(fn (int $n) => ['do' => 'knock', 'user' => $pair[$n % 2]->id, 'to' => $pair[1 - $n % 2]->id], range(1, HANDS)));

    $lasts[] = $a = $make->person();
    PulseKnockBudget::create(['user_id' => $a->id, 'window_started_at' => now(), 'spent' => 6, 'bonus' => 0, 'penalty' => 0]);
    $add('one first contact left, six people', array_map(fn (User $b) => ['do' => 'knock', 'user' => $a->id, 'to' => $b->id], $six()));

    $answered[] = $c = $requested($make->person($anyone), $b = $make->person(['contact_policy' => 'requests']));
    $add('accepted and declined', array_map(fn (int $n) => ['do' => $n % 2 ? 'accept' : 'decline', 'user' => $b->id, 'line' => $c->id], range(1, HANDS)));

    $signal = app(Doors::class)->open($make->person($anyone), 'Meet a plumber', 'week');
    $doors[] = $d = PulseDoor::where('signal_id', $signal->id)->firstOrFail();
    $add('six knock on a door for three', array_map(fn (User $u) => ['do' => 'door', 'user' => $u->id, 'door' => $d->id], $six()));

    $owners[] = $a = $make->person($anyone);
    $add('one opens a door six times', $same(['do' => 'open door', 'user' => $a->id]));

    $results[] = $c = $answeredLine($a = $make->person($anyone), $b = $make->person($anyone));
    app(OutcomeService::class)->propose($a, $c, 'won');
    $add('confirmed, disputed and proposed again', array_map(fn (int $n) => ['do' => ['confirm', 'dispute', 'propose'][$n % 3], 'user' => $n % 3 === 2 ? $a->id : $b->id, 'line' => $c->id], range($i, $i + HANDS - 1)));

    $reviews[] = $c = $answeredLine($a = $make->person($anyone), $b = $make->person($anyone));
    app(OutcomeService::class)->propose($a, $c, 'won');
    app(OutcomeService::class)->confirm($b, $c);
    $add('both review', array_map(fn (int $n) => ['do' => 'review', 'user' => $n % 2 ? $a->id : $b->id, 'line' => $c->id], range(1, HANDS)));

    $asker = $make->person($anyone);
    $asks[] = $need = $make->need($asker);
    $pages = array_map(fn () => $make->page(), range(1, 3));
    $add('the same request for quotes six times', $same(['do' => 'ask', 'user' => $asker->id, 'need' => $need->id, 'pages' => array_map(fn ($p) => $p->id, $pages)]));

    $c = PulseConversation::create(['type' => 'direct', 'kind' => 'quote', 'status' => 'requested', 'initiator_id' => $make->person()->id, 'entity_id' => $pages[0]->id, 'quote_group' => 'g'.$i, 'last_message_at' => now()]);
    $quotes[] = $c;
    $add('six answer the same request', $same(['do' => 'quote', 'user' => $pages[0]->created_by, 'line' => $c->id]));

    $takes[] = $group = ROUND.$i;
    $rows = array_map(function (PulseEntity $p) use ($asker, $group): PulseQuote {
        $c = PulseConversation::create(['type' => 'direct', 'kind' => 'quote', 'status' => 'open', 'initiator_id' => $asker->id, 'entity_id' => $p->id, 'quote_group' => $group, 'last_message_at' => now()]);

        return PulseQuote::create(['pulse_conversation_id' => $c->id, 'entity_id' => $p->id, 'amount_cents' => 100, 'currency' => 'ZAR', 'earliest_date' => now(), 'included' => 'x', 'valid_until' => now()->addDays(5), 'status' => 'sent']);
    }, $pages);
    $add('three quotes taken at once', array_map(fn (int $n) => ['do' => 'take', 'user' => $asker->id, 'quote' => $rows[$n % 3]->id], range(1, HANDS)));

    $people = $six();
    $by = ['user_id' => $people[0]->id];
    $liked[] = $p = PulsePost::factory()->create($by);
    $add('six react to a post', array_map(fn (User $u) => ['do' => 'react', 'user' => $u->id, 'post' => $p->id], $people));
    $pressed[] = $q = PulsePost::factory()->create($by);
    $add('one presses react six times', $same(['do' => 'react', 'user' => $people[0]->id, 'post' => $q->id]));
    $talked[] = $r = PulsePost::factory()->create($by);
    $add('six comment on a post', array_map(fn (User $u) => ['do' => 'comment', 'user' => $u->id, 'post' => $r->id], $people));
    $joined[] = $k = Community::factory()->create(['created_by' => $people[0]->id]);
    $add('six join a community', array_map(fn (User $u) => ['do' => 'join', 'user' => $u->id, 'community' => $k->id], $people));
    $followed[] = $page = $make->page();
    $add('six follow a page', array_map(fn (User $u) => ['do' => 'follow', 'user' => $u->id, 'page' => $page->id], $people));
    $add('six name a new page the same', array_map(fn (User $u) => ['do' => 'page', 'user' => $u->id, 'name' => 'Race '.ROUND.' Plumbing '.$i], $people));
    $rush[] = $u = $make->person();
    $add('one makes six pages, five allowed', array_map(fn (int $n) => ['do' => 'page', 'user' => $u->id, 'name' => "Rush {$i} {$n}"], range(1, HANDS)));

    $page = $make->page();
    $u = $make->person();
    $invited[] = $v = PulseEntityInvitation::create(['entity_id' => $page->id, 'email_hash' => InvitationService::hash($u->email), 'email_hint' => 'r', 'role' => 'editor', 'invited_by' => $page->created_by, 'expires_at' => now()->addDay()]);
    $add('one says yes to an invitation six times', $same(['do' => 'invited', 'user' => $u->id, 'invitation' => $v->id]));

    $left[] = $page = $make->page();
    $all = [$page->created_by, ...array_map(fn () => $make->member($page, null, 'owner')->id, range(2, HANDS))];
    $add('six owners leave at once', array_map(fn (int $id) => ['do' => 'leave', 'user' => $id, 'page' => $page->id], $all));

    $dms[] = $pair = [$make->person(), $make->person($anyone)];
    $add('one opens the same talk six times', $same(['do' => 'dm', 'user' => $pair[0]->id, 'to' => $pair[1]->id]));
}

DB::disconnect();
$start = microtime(true) + 1.5;
$hands = array_fill(0, HANDS, []);
foreach ($moments as $n => $jobs) {
    foreach (array_values($jobs) as $hand => $job) {
        $hands[$hand][] = $job + ['at' => $start + $n * GAP];
    }
}
$running = array_map(function (array $jobs): Process {
    $p = new Process([PHP_BINARY, '-d', 'memory_limit=512M', __FILE__, 'work'], null, null, json_encode($jobs), 300);
    $p->start();

    return $p;
}, $hands);
$answers = $errors = [];
foreach ($running as $p) {
    $p->wait();
    $did = json_decode((string) substr((string) strrchr($p->getOutput(), "\n"), 4), true);
    if ($did === null) {
        $errors[] = 'a process stopped: '.mb_substr($p->getErrorOutput().$p->getOutput(), 0, 300);

        continue;
    }
    foreach ($did['answers'] as $part => $list) {
        foreach ($list as $answer) {
            $answers[$part][$answer] = ($answers[$part][$answer] ?? 0) + 1;
        }
    }
    $errors = [...$errors, ...$did['errors']];
}
printf("%d at once, %d moments, %.1f s\n", HANDS, count($moments), microtime(true) - $start);
foreach ($answers as $part => $list) {
    echo "     {$part}: ".json_encode($list, JSON_UNESCAPED_UNICODE)."\n";
}

$bad = 0;
$check = function (string $what, mixed $is, mixed $should) use (&$bad): void {
    $bad += $is === $should ? 0 : 1;
    echo ($is === $should ? 'ok   ' : 'FAIL ').$what.': '.json_encode($is).($is === $should ? '' : ', should be '.json_encode($should))."\n";
};
$wrong = fn (array $list, callable $right): int => count(array_filter($list, fn ($x) => ! $right($x)));
$lines = fn (User $a, User $b) => PulseConversation::where('initiator_id', $a->id)->where('recipient_id', $b->id);
$did = fn (PulseConversation $c, string $action): int => PulseAuditEntry::where('action', $action)->where('subject_type', $c->getMorphClass())->where('subject_id', $c->id)->count();
$notices = fn (User $u): int => DB::table('notifications')->where('notifiable_id', $u->id)->where('type', PulseNotice::class)->count();
$spent = fn (User $u): int => (int) PulseKnockBudget::where('user_id', $u->id)->value('spent');

$check('messages kept', PulseMessage::where('pulse_conversation_id', $talk->id)->count() - $said, 72);
$check('contacted once, one notice, one first contact spent: pairs where not', $wrong($knocks, fn ($p) => $lines(...$p)->count() === 1 && $notices($p[1]) === 1 && $spent($p[0]) <= 1), 0);
$check('two who contact each other, one line each way at most: pairs where not', $wrong($crossed, fn ($p) => $lines(...$p)->count() <= 1 && $lines($p[1], $p[0])->count() <= 1 && $lines(...$p)->count() + $lines($p[1], $p[0])->count() >= 1), 0);
$check('the last first contact used once: people where not', $wrong($lasts, fn ($u) => $spent($u) === 7 && PulseConversation::where('initiator_id', $u->id)->count() === 1), 0);
$check('answered once: requests where not', $wrong($answered, fn ($c) => $did($c, 'line.accept') + $did($c, 'line.decline') === 1), 0);
$check('three through a door for three: doors where not', $wrong($doors, fn ($d) => PulseConversation::where('door_id', $d->id)->count() === 3 && (int) $d->fresh()->knocks_count === 3), 0);
$check('one door open: people where not', $wrong($owners, fn ($u) => PulseDoor::where('owner_id', $u->id)->where('status', PulseDoor::OPEN)->count() === 1), 0);
$check('a confirmed result stays, a disputed one goes: lines where not', $wrong($results, function ($c) use ($did): bool {
    $last = PulseAuditEntry::where('subject_type', $c->getMorphClass())->where('subject_id', $c->id)->whereIn('action', ['line.outcome_confirm', 'line.outcome_dispute', 'line.outcome_propose'])->orderBy('id')->pluck('action')->all();
    $confirmed = $did($c, 'line.outcome_confirm');
    $c->refresh();

    // Once both agreed nothing may follow it, and it must still stand.
    return $confirmed <= 1 && ($confirmed === 1) === $c->hasConfirmedOutcome() && ($confirmed === 0 || end($last) === 'line.outcome_confirm');
}), 0);
$check('both reviews in, both shown: lines where not', $wrong($reviews, fn ($c) => PulseReview::where('conversation_id', $c->id)->count() === 2 && PulseReview::where('conversation_id', $c->id)->whereNull('revealed_at')->doesntExist()), 0);
$check('three businesses asked once each: requests where not', $wrong($asks, fn ($n) => PulseConversation::where('context_id', $n->id)->where('context_type', 'need')->where('kind', 'quote')->count() === 3
    || PulseConversation::where('context_id', $n->id)->where('kind', 'quote')->where('context_type', $n->getMorphClass())->count() === 3), 0);
$check('one quote stands: requests where not', $wrong($quotes, fn ($c) => PulseQuote::where('pulse_conversation_id', $c->id)->where('status', PulseQuote::SENT)->count() === 1), 0);
$check('one quote taken: groups where not', $wrong($takes, fn ($g) => PulseQuote::whereIn('pulse_conversation_id', PulseConversation::where('quote_group', $g)->pluck('id'))->where('status', PulseQuote::ACCEPTED)->count() === 1), 0);
$check('six reactions, counted: posts where not', $wrong($liked, fn ($p) => $p->reactions()->count() === 6 && (int) $p->fresh()->reactions_count === 6), 0);
$check('pressed six times, the count is the rows: posts where not', $wrong($pressed, fn ($p) => $p->reactions()->count() === (int) $p->fresh()->reactions_count), 0);
$check('six comments, counted: posts where not', $wrong($talked, fn ($p) => $p->comments()->count() === 6 && (int) $p->fresh()->comments_count === 6), 0);
$check('six members, counted: communities where not', $wrong($joined, fn ($k) => DB::table('community_memberships')->where('community_id', $k->id)->count() === 6 && (int) $k->fresh()->members_count === 6), 0);
$check('six followers, counted: pages where not', $wrong($followed, fn ($e) => DB::table('pulse_entity_followers')->where('entity_id', $e->id)->count() === 6 && (int) $e->fresh()->followers_count === 6), 0);
$check('pages with the same name, all made', PulseEntity::where('name', 'like', 'Race '.ROUND.' Plumbing%')->count(), 36);
$check('five pages at most: people where not', $wrong($rush, fn ($u) => PulseEntity::where('created_by', $u->id)->count() === 5), 0);
$check('in the page once: invitations where not', $wrong($invited, fn ($v) => PulseEntityMember::where('entity_id', $v->entity_id)->where('role', 'editor')->count() === 1), 0);
$check('a page keeps an owner: pages where not', $wrong($left, fn ($e) => PulseEntityMember::where('entity_id', $e->id)->where('role', 'owner')->count() === 1), 0);
$check('one talk between two: pairs where not', $wrong($dms, fn ($p) => $lines(...$p)->count() === 1), 0);
$check('answered with an error', count($errors), 0);
$kinds = array_count_values($errors);
arsort($kinds);
foreach (array_slice($kinds, 0, 20, true) as $error => $times) {
    echo "     {$times} x {$error}\n";
}
exit($bad === 0 ? 0 : 1);
