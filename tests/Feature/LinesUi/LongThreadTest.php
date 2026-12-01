<?php

namespace Tests\Feature\LinesUi;

use App\Livewire\Pulse\Lines\Thread;
use App\Models\PulseConversation;
use App\Models\PulseMessage;
use App\Models\User;
use App\Services\Pulse\Lines\LineService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\LinesFixtures;
use Tests\TestCase;

/**
 * EA-4 X-01 and P-01: a long line opens on its newest messages, earlier ones are reachable, and the ten second poll
 * costs the same few queries however long the line is when nothing changed.
 */
class LongThreadTest extends TestCase
{
    use LinesFixtures;
    use RefreshDatabase;

    /** @return array{0: User, 1: User, 2: PulseConversation} */
    private function longLine(int $extra): array
    {
        $a = $this->person();
        $b = $this->person(['contact_policy' => 'anyone']);
        $c = $this->openLine($a, $b);

        $now = now();
        $rows = [];
        for ($i = 1; $i <= $extra; $i++) {
            $rows[] = [
                'pulse_conversation_id' => $c->id, 'user_id' => $i % 2 ? $a->id : $b->id, 'side' => $i % 2 ? 'initiator' : 'recipient',
                'body' => 'Message number '.$i.'.', 'kind' => 'text', 'created_at' => $now, 'updated_at' => $now,
            ];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('pulse_messages')->insert($chunk);
        }
        DB::table('pulse_conversations')->where('id', $c->id)->update(['last_message_at' => $now, 'last_message_side' => 'recipient']);

        return [$a, $b, $c->refresh()];
    }

    public function test_a_line_with_more_than_200_messages_opens_on_the_newest_and_reaches_back_to_the_first(): void
    {
        [$a, , $c] = $this->longLine(450);
        $total = PulseMessage::query()->where('pulse_conversation_id', $c->id)->count();
        $this->assertGreaterThan(400, $total);

        $thread = Livewire::actingAs($a)->test(Thread::class, ['conversation' => $c]);

        $html = $thread->html();
        $this->assertStringContainsString('Message number 450.', $html, 'the newest message is on screen');
        $this->assertStringContainsString('Message number 251.', $html, 'the newest window is 200 messages');
        $this->assertStringNotContainsString('Message number 250.', $html, 'older ones wait behind "Earlier messages"');
        $this->assertStringContainsString('Earlier messages', $html);
        $this->assertSame(200, substr_count($html, 'wire:key="m-'));

        $thread->call('loadEarlier');
        $html = $thread->html();
        $this->assertStringContainsString('Message number 51.', $html);
        $this->assertStringNotContainsString('Message number 50.', $html);
        $this->assertStringContainsString('Message number 450.', $html, 'the newest stays on screen');
        $this->assertStringContainsString('Earlier messages', $html);

        $thread->call('loadEarlier');
        $html = $thread->html();
        $this->assertStringContainsString('Message number 1.', $html, 'the first message is reachable');
        $this->assertSame($total, substr_count($html, 'wire:key="m-'));
        $this->assertStringNotContainsString('Earlier messages', $html, 'nothing earlier to load');
        $this->assertSame(0, $thread->get('fromId'));
    }

    public function test_a_short_line_shows_everything_and_no_earlier_control(): void
    {
        [$a, , $c] = $this->longLine(5);

        $html = Livewire::actingAs($a)->test(Thread::class, ['conversation' => $c])->html();

        $this->assertStringContainsString('Message number 1.', $html);
        $this->assertStringNotContainsString('Earlier messages', $html);
    }

    public function test_a_line_of_exactly_one_window_shows_no_earlier_control(): void
    {
        config(['pulse.lines.thread_window' => 10]);
        $a = $this->person();
        $b = $this->person(['contact_policy' => 'anyone']);
        $c = $this->openLine($a, $b);
        $have = PulseMessage::query()->where('pulse_conversation_id', $c->id)->count();
        for ($i = $have; $i < 10; $i++) {
            app(LineService::class)->send($i % 2 ? $a : $b, $c, 'Filler '.$i);
        }
        $this->assertSame(10, PulseMessage::query()->where('pulse_conversation_id', $c->id)->count());

        $html = Livewire::actingAs($a)->test(Thread::class, ['conversation' => $c->refresh()])->html();
        $this->assertStringNotContainsString('Earlier messages', $html);
        $this->assertSame(10, substr_count($html, 'wire:key="m-'));
    }

    public function test_new_messages_join_the_end_and_are_marked_read_on_the_poll(): void
    {
        [$a, $b, $c] = $this->longLine(250);
        $thread = Livewire::actingAs($a)->test(Thread::class, ['conversation' => $c]);
        $this->assertFalse(app(LineService::class)->isUnread($a, $c->refresh()));

        $this->travel(5)->seconds();
        app(LineService::class)->send($b, $c->refresh(), 'A brand new reply.');
        $this->assertTrue(app(LineService::class)->isUnread($a, $c->refresh()));

        $thread->call('refresh');
        $html = $thread->html();
        $this->assertStringContainsString('A brand new reply.', $html);
        $this->assertStringContainsString('Message number 51.', $html, 'the window does not slide: the earliest shown stays');
        $this->assertFalse(app(LineService::class)->isUnread($a, $c->refresh()), 'the poll marked it read');
    }

    public function test_a_poll_with_nothing_new_skips_the_render_and_costs_the_same_queries_for_a_long_line(): void
    {
        $count = function (int $messages): array {
            [$a, , $c] = $this->longLine($messages);
            $thread = Livewire::actingAs($a)->test(Thread::class, ['conversation' => $c]);

            $n = 0;
            DB::listen(function () use (&$n) {
                $n++;
            });
            $before = $n;
            $thread->call('refresh');

            return [$n - $before, $thread];
        };

        [$short] = $count(3);
        $this->app['events']->forget('Illuminate\Database\Events\QueryExecuted');
        [$long, $thread] = $count(400);

        $this->assertLessThanOrEqual(6, $long, 'a quiet poll is a handful of queries');
        $this->assertSame($short, $long, 'and does not grow with the line');
        $this->assertStringNotContainsString('Message number', (string) data_get($thread->effects, 'html'), 'nothing re-rendered');
    }

    public function test_the_poll_re_renders_when_a_message_is_erased(): void
    {
        [$a, , $c] = $this->longLine(5);
        $thread = Livewire::actingAs($a)->test(Thread::class, ['conversation' => $c]);

        DB::table('pulse_messages')->where('pulse_conversation_id', $c->id)->where('body', 'Message number 4.')
            ->update(['body' => 'This message was deleted.', 'erased_at' => now()]);

        $thread->call('refresh');
        $this->assertStringNotContainsString('Message number 4.', $thread->html());
        $this->assertStringContainsString('This message was deleted.', $thread->html());
    }
}
