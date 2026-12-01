<?php

namespace App\Services\Pulse\Lines;

use App\Models\User;
use App\Notifications\PulseNotice;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * The one door every Pulse notification goes through. Transactional categories (lines, outcomes, system) always
 * get an in app notification; matches and digest need the person's in app preference. Email is sent only when the
 * preferences allow it and email is set to instant (system mail ignores the frequency); in quiet hours it is held
 * until they end. A payload with a `coalesce_key` folds into the person's unread notification with the same key.
 * Pulse never sends marketing from a business to a person: nothing here accepts a sender other than the platform.
 */
class Notifier
{
    public function __construct(private readonly NotificationPrefs $prefs) {}

    /**
     * @param  array<string, mixed>  $payload  type, title, body (optional), route {name, params} (optional), coalesce_key (optional)
     */
    public function notify(User $u, string $category, array $payload): void
    {
        if (! in_array($category, NotificationPrefs::CATEGORIES, true)) {
            throw new InvalidArgumentException("Unknown notification category [{$category}].");
        }

        $payload['category'] = $category;
        $payload['type'] ??= $category;
        $payload['title'] ??= '';

        if (isset($payload['route']['name']) && Route::has($payload['route']['name'])) {
            $payload['url'] = route($payload['route']['name'], $payload['route']['params'] ?? []);
        }

        $transactional = in_array($category, NotificationPrefs::TRANSACTIONAL, true);

        if (! $transactional && ! $this->prefs->allowed($u, $category, 'in_app')) {
            return;
        }

        if ($this->coalesce($u, $payload)) {
            return; // folded into an unread one: no second email either
        }

        $notice = new PulseNotice($payload, ['database']);
        $notice->id = (string) Str::uuid();
        $u->notifyNow($notice);

        if ($category === 'digest' || ! $this->prefs->allowed($u, $category, 'email')) {
            return;
        }

        // Daily and weekly people get Lines and outcome items in their digest (DigestBuilder::waiting(), EA-3 E-04);
        // "off" means no email except system mail. System mail ignores the frequency.
        if ($category !== 'system' && $this->prefs->frequency($u) !== 'instant') {
            return;
        }

        $mail = new PulseNotice($payload, ['mail']);

        // Quiet hours hold the email until they end instead of dropping it (EA-3, E-10). A queue that runs jobs on the
        // spot cannot hold anything, so there the email is left out as before. If the person reads the in-app copy in
        // the meantime, the held email is not sent (PulseNotice::shouldSend()).
        if (($until = $this->prefs->quietUntil($u)) !== null) {
            if (! $this->queueCanDelay()) {
                return;
            }

            $mail->delay($until);
            $mail->unlessReadId = $notice->id;
        }

        try {
            $u->notify($mail);
        } catch (Throwable $e) {
            report($e); // the in app copy is saved; a mail failure must not undo the action
        }
    }

    private function queueCanDelay(): bool
    {
        $connection = (string) config('queue.default');

        return config("queue.connections.{$connection}.driver") !== 'sync';
    }

    /** @return bool true when folded into an existing unread notification */
    private function coalesce(User $u, array $payload): bool
    {
        $key = $payload['coalesce_key'] ?? null;

        if ($key === null) {
            return false;
        }

        $existing = DatabaseNotification::query()
            ->where('notifiable_type', $u->getMorphClass())
            ->where('notifiable_id', $u->id)
            ->where('type', PulseNotice::class)
            ->whereNull('read_at')
            ->where('data', 'like', '%"coalesce_key":'.json_encode($key).'%')
            ->latest()
            ->first();

        if ($existing === null) {
            return false;
        }

        $data = $existing->data;
        $payload['count'] = (int) ($data['count'] ?? 1) + 1;
        $existing->forceFill(['data' => $payload])->save();
        $existing->touch();

        return true;
    }
}
