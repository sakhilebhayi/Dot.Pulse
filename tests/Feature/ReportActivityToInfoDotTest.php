<?php

namespace Tests\Feature;

use App\Models\Community;
use App\Models\CommunityJoinRequest;
use App\Models\PulseConversation;
use App\Models\PulseEntity;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\LinesFixtures;
use Tests\TestCase;

/**
 * Digital office O5: each company linked to InfoDot gets one complete report of who waits on it in Dot.Pulse (requests to its page not
 * yet answered, open lines where the other side wrote last, requests to join its private communities) with its card figures. Items
 * never carry a message or a sender's name, and nothing comes from another company's page.
 */
class ReportActivityToInfoDotTest extends TestCase
{
    use LinesFixtures;
    use RefreshDatabase;

    private const HUB = 'https://hub.test';

    private const COMPANY = '55555555-5555-4555-8555-555555555555';

    /** @var list<array<string, mixed>> */
    private array $reports = [];

    private bool $hubDown = false;

    private User $owner;

    private Team $company;

    private PulseEntity $shop;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        config(['dotconnect.enabled' => true, 'dotconnect.platform' => 'pulse', 'dotconnect.hub' => self::HUB, 'dotconnect.secret' => Str::random(40)]);

        Http::fake([self::HUB.'/api/connect/v1/activity' => function (Request $request) {
            if ($this->hubDown) {
                return Http::response(null, 500);
            }
            $this->reports[] = $request->data();

            return Http::response(['saved' => count($request['items'])]);
        }]);

        $this->owner = $this->person();
        $this->company = Team::factory()->create(['user_id' => $this->owner->id, 'personal_team' => false]);
        $this->company->forceFill(['infodot_team_uuid' => self::COMPANY])->save();
        $this->shop = $this->page($this->owner, ['name' => 'Moyo Plumbing']);
        $this->shop->forceFill(['infodot_business_ref' => self::COMPANY])->save();
        $this->customer = $this->person();
    }

    /** @param  array<string, mixed>  $over */
    private function line(PulseEntity $page, string $status, array $over = []): PulseConversation
    {
        $line = PulseConversation::query()->create(array_merge([
            'kind' => 'enquiry', 'status' => $status, 'initiator_id' => $this->customer->id, 'entity_id' => $page->id,
            'last_message_at' => now()->subDay(), 'last_message_side' => 'initiator',
        ], $over));
        $line->forceFill(['created_at' => $over['created_at'] ?? now()->subDays(2)])->save();

        return $line;
    }

    public function test_who_waits_on_the_company_goes_to_its_owners_and_admins_without_any_message_or_name(): void
    {
        $quote = $this->line($this->shop, PulseConversation::REQUESTED, ['kind' => 'quote', 'context_title' => 'Geyser repair', 'created_at' => '2026-12-09 08:00:00']);
        $this->line($this->shop, PulseConversation::REQUESTED, ['ignored_at' => now()->subHour()]);
        $theirTurn = $this->line($this->shop, PulseConversation::OPEN, ['last_message_at' => '2026-12-10 15:00:00']);
        $this->line($this->shop, PulseConversation::OPEN, ['last_message_side' => 'recipient']);
        $this->line($this->shop, PulseConversation::CLOSED);
        $this->line($this->page(null, ['name' => 'Someone Else']), PulseConversation::REQUESTED);

        $club = Community::factory()->create(['team_id' => $this->company->id, 'visibility' => 'private', 'name' => 'Plumbers Circle']);
        $ask = CommunityJoinRequest::query()->create(['community_id' => $club->id, 'user_id' => $this->customer->id, 'status' => CommunityJoinRequest::PENDING]);
        CommunityJoinRequest::query()->create(['community_id' => $club->id, 'user_id' => $this->person()->id, 'status' => CommunityJoinRequest::APPROVED]);

        $this->artisan('pulse:report-activity')->assertSuccessful();

        $this->assertCount(1, $this->reports);
        $report = $this->reports[0];
        $this->assertSame([self::COMPANY, true], [$report['company'], $report['complete']]);

        $items = collect($report['items'])->keyBy('id');
        $this->assertEqualsCanonicalizing(
            ['line-'.$quote->id, 'line-'.$theirTurn->id, 'join-'.$ask->id],
            $items->keys()->all(),
            'Not the request let lapse, the line where the business wrote last, the closed line, another page\'s request or a decided join request',
        );
        $this->assertSame(['Quote request about Geyser repair waiting for an answer', 'Sent 9 Dec', 'reply', 'high'],
            [$items['line-'.$quote->id]['title'], $items['line-'.$quote->id]['what'], $items['line-'.$quote->id]['kind'], $items['line-'.$quote->id]['priority']]);
        $this->assertSame(['Enquiry: waiting for your reply', 'Last message 10 Dec'], [$items['line-'.$theirTurn->id]['title'], $items['line-'.$theirTurn->id]['what']]);
        $this->assertSame(['Request to join Plumbers Circle', 'approval'], [$items['join-'.$ask->id]['title'], $items['join-'.$ask->id]['kind']]);
        $this->assertSame('line-'.$quote->id, $report['items'][0]['id'], 'An unanswered request comes first');

        $this->assertTrue(collect($report['items'])->every(fn ($i) => $i['audience'] === 'approvers' && ! isset($i['person'])));
        $this->assertStringNotContainsString($this->customer->name, json_encode($report['items']), 'No sender is named');

        $figures = collect($report['summary'])->keyBy('label');
        $this->assertSame([1, 1, 1, 5], [$figures['Requests to answer']['count'], $figures['Waiting for your reply']['count'], $figures['Join requests']['count'], $figures['New lines this week']['count']]);
    }

    public function test_a_company_without_a_linked_page_still_reports_and_others_are_left_out(): void
    {
        $this->shop->forceFill(['infodot_business_ref' => null])->save();
        $this->line($this->shop, PulseConversation::REQUESTED);

        $this->artisan('pulse:report-activity')->assertSuccessful();
        $this->assertSame([], $this->reports[0]['items'], 'A page not linked to the company is not its page');
        $this->assertSame([0, 0, 0, 0], collect($this->reports[0]['summary'])->pluck('count')->all());

        $this->reports = [];
        $this->company->forceFill(['personal_team' => true])->save();
        $this->artisan('pulse:report-activity')->assertSuccessful();
        $this->assertSame([], $this->reports, 'A personal workspace is not a company');
    }

    public function test_nothing_is_sent_while_connect_is_off_and_an_unreachable_hub_does_not_fail_the_run(): void
    {
        config(['dotconnect.enabled' => false]);
        $this->artisan('pulse:report-activity')->assertSuccessful();
        $this->assertSame([], $this->reports);

        config(['dotconnect.enabled' => true]);
        $this->hubDown = true;
        $this->artisan('pulse:report-activity')->expectsOutputToContain('1 not reached')->assertSuccessful();
    }
}
