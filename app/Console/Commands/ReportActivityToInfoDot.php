<?php

namespace App\Console\Commands;

use App\Models\Community;
use App\Models\CommunityJoinRequest;
use App\Models\PulseConversation;
use App\Models\PulseEntity;
use App\Models\Team;
use Carbon\CarbonImmutable;
use Dot\Connect\Hub\Hub;
use Dot\Connect\Support\Connect;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Digital office, O5: tells InfoDot, for each company linked to it, who in Dot.Pulse is waiting on the company, and the figures for its
 * Dot.Pulse card. The company's business page is the one linked to it (pulse_entities.infodot_business_ref, set when the page is
 * linked to the InfoDot company). Pulse's own rules decide what waits: a request to the page not yet answered or let lapse, an open
 * line where the other side wrote last, and a request to join one of the company's private communities.
 *
 * Lines are private: an item names the kind of line and what it is about, never a message, and never the sender (a sender may have
 * hidden who they are). Items go to the company's owners and admins. Each report is the company's whole current set ("complete"),
 * so anything answered drops out on the next run. Nothing runs while Dot Connect is off.
 */
class ReportActivityToInfoDot extends Command
{
    protected $signature = 'pulse:report-activity';

    protected $description = 'Send each linked company\'s unanswered lines and join requests to its InfoDot office.';

    /** InfoDot takes at most this many items in one report. */
    private const LIMIT = 100;

    /** What each kind of line is called on the office. */
    private const KIND_LABELS = [
        'dm' => 'Message', 'enquiry' => 'Enquiry', 'quote' => 'Quote request', 'application' => 'Job application',
        'intro' => 'Introduction', 'collab' => 'Collaboration request', 'invite' => 'Invitation',
    ];

    public function handle(Hub $hub): int
    {
        if (! Connect::enabled()) {
            $this->info('Dot Connect is off; nothing sent.');

            return self::SUCCESS;
        }

        $sent = 0;
        $failed = 0;

        Team::query()->whereNotNull('infodot_team_uuid')->where('personal_team', false)->orderBy('id')
            ->each(function (Team $team) use ($hub, &$sent, &$failed) {
                $page = PulseEntity::query()->where('infodot_business_ref', $team->infodot_team_uuid)->first();

                try {
                    $response = $hub->request()->post('/activity', [
                        'company' => $team->infodot_team_uuid,
                        'items' => $this->items($team, $page),
                        'complete' => true,
                        'summary' => $this->summary($team, $page),
                    ]);
                } catch (\Throwable $e) {
                    report($e);
                    $failed++;

                    return;
                }

                // 404: the company no longer holds Dot.Pulse on InfoDot, or does not exist there. Nothing to tell it.
                $response->successful() || $response->status() === 404 ? $sent++ : $failed++;
            });

        $this->info("Reported for {$sent} companies, {$failed} not reached.");

        return self::SUCCESS;
    }

    /**
     * The company's figures for its Dot.Pulse card. A figure with nothing in it is still sent, so the card can say none.
     *
     * @return list<array{label: string, count: int, tone: string, url: string}>
     */
    private function summary(Team $team, ?PulseEntity $page): array
    {
        $requests = $page ? $this->requests($page)->count() : 0;
        $replies = $page ? $this->replies($page)->count() : 0;
        $joins = $this->joinRequests($team)->count();
        $new = $page ? PulseConversation::query()->where('entity_id', $page->id)->where('created_at', '>=', now()->subDays(7))->count() : 0;
        $lines = route('lines');

        return [
            ['label' => 'Requests to answer', 'count' => $requests, 'tone' => $requests > 0 ? 'attention' : 'normal', 'url' => $lines],
            ['label' => 'Waiting for your reply', 'count' => $replies, 'tone' => $replies > 0 ? 'warning' : 'normal', 'url' => $lines],
            ['label' => 'Join requests', 'count' => $joins, 'tone' => $joins > 0 ? 'warning' : 'normal', 'url' => $lines],
            ['label' => 'New lines this week', 'count' => $new, 'tone' => $new > 0 ? 'good' : 'normal', 'url' => $lines],
        ];
    }

    /** @return list<array<string, string>> */
    private function items(Team $team, ?PulseEntity $page): array
    {
        $items = collect();

        if ($page !== null) {
            $items = $items
                ->concat($this->requests($page)->orderBy('created_at')->orderBy('id')->limit(self::LIMIT)->get()
                    ->map(fn (PulseConversation $line) => $this->item('line-'.$line->id, $this->about($line).' waiting for an answer',
                        'Sent '.$line->created_at->format('j M'), $line->created_at, 'high', route('lines.show', $line->id))))
                ->concat($this->replies($page)->orderBy('last_message_at')->orderBy('id')->limit(self::LIMIT)->get()
                    ->map(fn (PulseConversation $line) => $this->item('line-'.$line->id, $this->about($line).': waiting for your reply',
                        'Last message '.$line->last_message_at->format('j M'), $line->last_message_at, 'normal', route('lines.show', $line->id))));
        }

        $items = $items->concat($this->joinRequests($team)->with('community')->orderBy('created_at')->orderBy('id')->limit(self::LIMIT)->get()
            ->map(fn (CommunityJoinRequest $request) => $this->item('join-'.$request->id, 'Request to join '.$request->community->name,
                'Asked on '.$request->created_at->format('j M'), $request->created_at, 'normal', route('communities.show', $request->community), 'approval')));

        return $items->sortBy([['priority', 'asc'], ['at', 'asc']])->take(self::LIMIT)->values()->all();
    }

    /**
     * A request to the page not yet answered, and not let lapse (Pulse's own "awaiting an answer").
     *
     * @return Builder<PulseConversation>
     */
    private function requests(PulseEntity $page): Builder
    {
        return PulseConversation::query()->where('entity_id', $page->id)->where('status', PulseConversation::REQUESTED)->whereNull('ignored_at');
    }

    /**
     * An open line where the other side wrote last.
     *
     * @return Builder<PulseConversation>
     */
    private function replies(PulseEntity $page): Builder
    {
        return PulseConversation::query()->where('entity_id', $page->id)->where('status', PulseConversation::OPEN)
            ->where('last_message_side', 'initiator')->whereNotNull('last_message_at');
    }

    /** @return Builder<CommunityJoinRequest> */
    private function joinRequests(Team $team): Builder
    {
        return CommunityJoinRequest::query()->where('status', CommunityJoinRequest::PENDING)
            ->whereIn('community_id', Community::query()->where('team_id', $team->id)->select('id'));
    }

    /** "Quote request about Geyser repair": the kind of line, and what it is about when the line says. */
    private function about(PulseConversation $line): string
    {
        $kind = self::KIND_LABELS[$line->kind] ?? 'Line';
        $subject = trim((string) $line->context_title);

        return $subject === '' ? $kind : $kind.' about '.$subject;
    }

    /** @return array<string, string> */
    private function item(string $id, string $title, string $what, \DateTimeInterface $at, string $priority, string $url, string $kind = 'reply'): array
    {
        return [
            'id' => $id,
            'title' => mb_substr($title, 0, 160),
            'what' => $what,
            'kind' => $kind,
            'url' => $url,
            'at' => CarbonImmutable::instance($at)->toIso8601String(),
            'priority' => $priority,
            'audience' => 'approvers',
        ];
    }
}
