<?php

namespace Tests\Feature;

use App\Actions\Jetstream\DeleteUser;
use App\Models\PulseEntity;
use App\Models\PulseMessage;
use App\Models\PulseReview;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\LinesFixtures;
use Tests\TestCase;

/**
 * EA-2 (D-01, D-04, D-06, D-07, D-09): deleting an account goes through the eraser, keeps what other people hold, refuses while
 * the person is the only owner of a page, and leaves a record of the deletion.
 */
class AccountDeletionKeepsOtherPeoplesRecordsTest extends TestCase
{
    use LinesFixtures;
    use RefreshDatabase;

    public function test_the_other_sides_thread_and_review_survive_the_deletion_and_the_words_do_not(): void
    {
        $seller = $this->person();
        $page = $this->page($seller);
        $page->forceFill(['moderation' => 'approved'])->save();
        $this->member($page, null, 'admin');
        $buyer = $this->person();
        $line = $this->openLine($buyer, $page);
        $message = PulseMessage::query()->create(['pulse_conversation_id' => $line->id, 'user_id' => $buyer->id, 'body' => 'My private words', 'kind' => 'text', 'side' => 'initiator']);
        $review = PulseReview::query()->create(['user_id' => $buyer->id, 'reviewable_type' => $page->getMorphClass(), 'reviewable_id' => $page->id, 'rating' => 5, 'body' => 'Great work']);

        app(DeleteUser::class)->delete($buyer);

        $this->assertNull(User::query()->find($buyer->id));
        $kept = PulseMessage::query()->find($message->id);
        $this->assertNotNull($kept, 'the other side keeps its thread');
        $this->assertNull($kept->user_id);
        $this->assertStringNotContainsString('private words', (string) $kept->body);
        $this->assertNotNull(PulseReview::query()->find($review->id), 'the page keeps its review');
        $this->assertNull(PulseReview::query()->find($review->id)->user_id);
        $this->assertNotNull(PulseEntity::query()->find($page->id), 'the page stays');
    }

    public function test_a_page_someone_created_keeps_existing_for_its_other_owners(): void
    {
        $creator = $this->person();
        $page = $this->page($creator);
        $coOwner = $this->person();
        DB::table('pulse_entity_members')->insert(['entity_id' => $page->id, 'user_id' => $coOwner->id, 'role' => 'owner', 'created_at' => now(), 'updated_at' => now()]);

        app(DeleteUser::class)->delete($creator);

        $this->assertNotNull(PulseEntity::query()->find($page->id));
        $this->assertNull(PulseEntity::query()->find($page->id)->created_by);
    }

    public function test_the_only_owner_of_a_page_is_asked_to_hand_it_over_first(): void
    {
        $owner = $this->person();
        $page = $this->page($owner);

        try {
            app(DeleteUser::class)->delete($owner);
            $this->fail('the deletion should have been refused');
        } catch (ValidationException $e) {
            $this->assertStringContainsString($page->slug, $e->errors()['password'][0]);
        }

        $this->assertNotNull(User::query()->find($owner->id), 'nothing was deleted');
        $this->assertNotNull(PulseEntity::query()->find($page->id));
    }

    public function test_every_notification_held_for_the_account_goes_and_the_name_goes_from_other_peoples(): void
    {
        $gone = $this->person([], ['name' => 'Nokuthula Dlamini']);
        $other = $this->person();
        $row = fn (string $type, int $to, array $data) => DB::table('notifications')->insert(['id' => (string) Str::uuid(), 'type' => $type, 'notifiable_type' => (new User)->getMorphClass(), 'notifiable_id' => $to, 'data' => json_encode($data), 'created_at' => now(), 'updated_at' => now()]);
        $row('App\\Notifications\\SomethingElse', $gone->id, ['message' => 'for the deleted person']);
        $row('App\\Notifications\\NewFollower', $other->id, ['message' => 'Nokuthula Dlamini followed you']);

        app(DeleteUser::class)->delete($gone);

        $this->assertSame(0, DB::table('notifications')->where('notifiable_id', $gone->id)->count());
        $this->assertStringNotContainsString('Nokuthula', (string) DB::table('notifications')->where('notifiable_id', $other->id)->value('data'));
    }

    public function test_the_deletion_is_audited_and_the_digest_database_default_is_off(): void
    {
        $person = $this->person();

        app(DeleteUser::class)->delete($person);

        $this->assertSame(1, DB::table('pulse_audit_log')->where('action', 'account.delete')->count());

        $default = collect(Schema::getColumns('pulse_notification_prefs'))->firstWhere('name', 'digest')['default'] ?? null;
        $this->assertContains((string) $default, ['0', 'false', "'0'", "'false'"]);
    }
}
