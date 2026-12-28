<?php

namespace App\Services;

use App\Events\CommentPosted;
use App\Models\PulseComment;
use App\Models\PulseModerationLog;
use App\Models\PulsePost;
use App\Models\User;
use App\Notifications\ContentRemoved;
use App\Services\Pulse\Entities\ContentGate;
use App\Support\TakeTurns;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Comments and replies get the same automatic content rules as posts (M-01): ContentGate, which runs LocalRules.
 *
 * - allow: the comment is public at once, as before;
 * - block: the write is refused with the rules' reason, in the field the person typed in;
 * - hold (or no rules installed and the author not trusted: "pending"): the comment is kept but hidden from everyone
 *   (stored soft-deleted, so no list, count, feed or broadcast can show it) and a "hold" entry in the moderation log
 *   puts it in the moderation queue. A moderator approves it (it appears, the count follows) or rejects it (it stays
 *   hidden, the author is told, no names).
 *
 * "Held" is therefore: soft-deleted, and the newest moderation-log entry about it is "hold". An approval, a rejection
 * or a moderator's removal adds a newer entry, so a decided comment never comes back to the queue, and a comment the
 * author deleted after approval is not mistaken for a held one. No schema change.
 */
class CommentModeration
{
    public const HOLD = 'hold';

    public function __construct(private readonly ContentGate $gate) {}

    /**
     * The rules' decision for this text, or a ValidationException on $field when they block it.
     *
     * @return bool true when the comment must be held for a moderator
     *
     * @throws ValidationException
     */
    public function mustHold(User $author, string $body, string $field, ?PulseComment $editing = null): bool
    {
        $recent = PulseComment::withTrashed()
            ->where('user_id', $author->id)
            ->where('created_at', '>=', now()->subDay())
            ->when($editing, fn ($q) => $q->whereKeyNot($editing->id))
            ->latest('id')->limit(40)->pluck('body')->all();

        $lastHour = PulseComment::withTrashed()
            ->where('user_id', $author->id)
            ->where('created_at', '>=', now()->subMinutes((int) config('pulse.moderation.velocity_window_minutes', 60)))
            ->when($editing, fn ($q) => $q->whereKeyNot($editing->id))
            ->count();

        try {
            $decision = $this->gate->decide($author, $body, ['kind' => 'comment', 'public' => true, 'recent_texts' => $recent, 'recent_count' => $lastHour]);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages([$field => collect($e->errors())->flatten()->first() ?? 'This cannot be published. Edit it and try again.']);
        }

        return $decision['moderation'] !== 'approved';
    }

    /** Hide a comment for review and put it in the queue. Its replies are left alone (they are hidden with it). */
    public function hold(PulseComment $comment, ?string $why = null): void
    {
        TakeTurns::on($comment->post()->withTrashed()->firstOrFail(), function () use ($comment, $why) {
            $comment->refresh(); // as saved, also when this has to start again

            if (! $comment->trashed()) {
                // Not delete(): that would also take the replies, which belong to other people.
                $comment->forceFill(['deleted_at' => now()])->saveQuietly();
            }

            PulseModerationLog::create([
                'moderator_id' => null,
                'target_type' => PulseComment::class,
                'target_id' => $comment->id,
                'action' => self::HOLD,
                'rationale' => $why ?? 'The automatic rules held this comment for a person to check.',
                'is_ai_decision' => false,
            ]);

            PulsePost::syncCommentsCount($comment->pulse_post_id);
        });
    }

    /** Held comments, oldest first, optionally limited to some posts' communities. */
    public function heldQuery(): Builder
    {
        return PulseComment::onlyTrashed()->whereIn('pulse_comments.id', function ($q) {
            $q->select('l.target_id')->from('pulse_moderation_logs as l')
                ->where('l.target_type', PulseComment::class)
                ->where('l.action', self::HOLD)
                ->whereRaw('l.id = (select max(l2.id) from pulse_moderation_logs as l2 where l2.target_type = l.target_type and l2.target_id = l.target_id)');
        });
    }

    public function isHeld(PulseComment $comment): bool
    {
        return $comment->trashed() && $this->heldQuery()->whereKey($comment->id)->exists();
    }

    public function approve(PulseComment $comment, User $moderator): bool
    {
        if (! $this->isHeld($comment)) {
            return false;
        }

        TakeTurns::on($comment->post()->withTrashed()->firstOrFail(), function () use ($comment, $moderator) {
            $comment->refresh();
            $comment->restore();
            $this->log($moderator, $comment, 'approve', null);
            PulsePost::syncCommentsCount($comment->pulse_post_id);
        });

        try {
            CommentPosted::dispatch($comment);
        } catch (\Throwable $e) {
            report($e);
        }

        return true;
    }

    public function reject(PulseComment $comment, User $moderator, string $reason): bool
    {
        if (! $this->isHeld($comment)) {
            return false;
        }

        $this->log($moderator, $comment, 'reject', $reason);

        try {
            $comment->author?->notify(new ContentRemoved('comment'));
        } catch (\Throwable $e) {
            report($e);
        }

        return true;
    }

    private function log(User $moderator, PulseComment $comment, string $action, ?string $reason): void
    {
        PulseModerationLog::create([
            'moderator_id' => $moderator->id,
            'target_type' => PulseComment::class,
            'target_id' => $comment->id,
            'action' => $action,
            'rationale' => $reason !== null ? trim($reason) : null,
            'is_ai_decision' => false,
        ]);
    }
}
