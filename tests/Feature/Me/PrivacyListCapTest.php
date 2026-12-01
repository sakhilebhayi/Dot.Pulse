<?php

namespace Tests\Feature\Me;

use App\Livewire\Pulse\Me\Privacy;
use App\Models\PulseReview;
use App\Models\User;
use App\Services\Pulse\Lines\ReviewService;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/** EA-4 P-03: the blocks and mutes lists, and a person's own reviews, are capped instead of growing without end. */
class PrivacyListCapTest extends MeTestCase
{
    public function test_blocks_and_mutes_show_the_newest_hundred_and_say_how_many_there_are(): void
    {
        $me = $this->member();
        $others = User::factory()->count(Privacy::LIST_CAP + 20)->create();
        $now = now();

        DB::table('pulse_blocks')->insert($others->map(fn ($u) => ['blocker_id' => $me->id, 'blocked_id' => $u->id, 'created_at' => $now, 'updated_at' => $now])->all());
        DB::table('pulse_mutes')->insert($others->map(fn ($u) => ['user_id' => $me->id, 'kind' => 'user', 'target' => (string) $u->id, 'created_at' => $now, 'updated_at' => $now])->all());
        DB::table('pulse_profiles')->where('user_id', $others->last()->id)->update(['discoverability' => 'anonymous']);
        DB::table('pulse_profiles')->insertOrIgnore(['user_id' => $others->last()->id, 'role' => 'customer', 'discoverability' => 'anonymous', 'created_at' => $now, 'updated_at' => $now]);

        $page = Livewire::actingAs($me)->test(Privacy::class);
        $blocks = $page->instance()->blocks();
        $mutes = $page->instance()->mutes();

        $this->assertCount(Privacy::LIST_CAP, $blocks['people']);
        $this->assertSame(Privacy::LIST_CAP + 20, $blocks['total']);
        $this->assertSame($others->last()->id, $blocks['people']->first()['id'], 'the newest block first');
        $this->assertSame('An anonymous professional', $blocks['people']->first()['label'], 'an anonymous person stays unnamed');
        $this->assertCount(Privacy::LIST_CAP, $mutes);
        $page->assertSee('Showing the '.Privacy::LIST_CAP.' most recent of '.(Privacy::LIST_CAP + 20))
            ->assertSee('Showing '.Privacy::LIST_CAP.' of '.(Privacy::LIST_CAP + 20));
    }

    public function test_the_lists_cost_a_fixed_number_of_queries(): void
    {
        $me = $this->member();
        $others = User::factory()->count(30)->create();
        $now = now();
        DB::table('pulse_blocks')->insert($others->map(fn ($u) => ['blocker_id' => $me->id, 'blocked_id' => $u->id, 'created_at' => $now, 'updated_at' => $now])->all());
        DB::table('pulse_mutes')->insert($others->map(fn ($u) => ['user_id' => $me->id, 'kind' => 'user', 'target' => (string) $u->id, 'created_at' => $now, 'updated_at' => $now])->all());

        $page = Livewire::actingAs($me)->test(Privacy::class);
        $n = 0;
        DB::listen(function () use (&$n) {
            $n++;
        });
        $page->instance()->blocks();
        $page->instance()->mutes();

        $this->assertLessThanOrEqual(10, $n, 'not two queries per person on the list');
    }

    public function test_a_persons_own_reviews_are_capped(): void
    {
        $me = $this->member();
        $now = now();
        DB::table('pulse_reviews')->insert(collect(range(1, 105))->map(fn ($i) => [
            'user_id' => $me->id, 'reviewable_type' => 'user', 'reviewable_id' => $me->id + $i, 'rating' => 5, 'created_at' => $now, 'updated_at' => $now,
        ])->all());

        $this->assertSame(105, PulseReview::query()->where('user_id', $me->id)->count());
        $this->assertCount(100, app(ReviewService::class)->mine($me));
        $this->assertCount(10, app(ReviewService::class)->mine($me, 10));
    }
}
