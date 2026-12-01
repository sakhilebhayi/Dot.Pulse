<?php

namespace App\Support;

use App\Models\User;
use App\Services\Pulse\Entities\ContentGate;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * A display name is public text: it sits next to every post, comment and follow. It goes through the same
 * deterministic content rules as posts (LocalRules) before it is saved (U-01). A name has no "held" state, so anything
 * the rules would not publish at once (hold or block) is refused with the rules' own reason. Output is escaped
 * everywhere regardless; this is about threats, scams, contact details and links posing as a name.
 */
class DisplayName
{
    /**
     * @return string the trimmed name, safe to save
     *
     * @throws ValidationException when the rules would not publish it
     */
    public function check(User $user, string $name, ?string $errorBag = null): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? $name);

        $class = (string) (config('pulse.entities.rules_class') ?: ContentGate::LOCAL_RULES);

        if ($name === '' || ! class_exists($class)) {
            return $name;
        }

        try {
            // A name is short and stands alone: no duplicate or posting-speed history applies to it.
            $verdict = app($class)->assess($name, $user, ['kind' => 'name', 'public' => true, 'recent_texts' => [], 'recent_count' => 0]);
        } catch (Throwable $e) {
            report($e);

            return $name;
        }

        if (! is_array($verdict) || ($verdict['verdict'] ?? null) === 'allow') {
            return $name;
        }

        $first = collect((array) ($verdict['flags'] ?? []))->first();
        $why = is_array($first) ? (string) ($first['text'] ?? '') : '';

        $e = ValidationException::withMessages([
            'name' => 'This name cannot be used. '.($why !== '' ? str_replace(['It was not published.', ' It was not published'], '', $why) : 'Choose a plain name.'),
        ]);

        if ($errorBag !== null) {
            $e->errorBag($errorBag);
        }

        throw $e;
    }
}
