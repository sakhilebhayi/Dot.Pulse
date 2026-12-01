<?php

namespace App\Livewire\Profile;

use App\Services\Pulse\Entities\ProfileService;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Component;

/**
 * PulseProfile::headline/bio/skills existed on the model with no form to
 * write them from anywhere in the app — the public profile page
 * (livewire.pulse.user-profile) could only ever display fields nobody could
 * set. expertise_tags is a second, distinct array field on the same model
 * left out of this form deliberately: its purpose (vs. skills) was never
 * defined, and guessing at a second tag input would be inventing scope, not
 * filling it.
 */
class UpdatePulseProfileForm extends Component
{
    public string $headline = '';

    public string $bio = '';

    public array $skills = [];

    public string $newSkill = '';

    public function mount(): void
    {
        $profile = auth()->user()->pulseProfile;

        $this->headline = $profile?->headline ?? '';
        $this->bio = $profile?->bio ?? '';
        $this->skills = $profile?->skills ?? [];
    }

    public function addSkill(): void
    {
        $skill = trim($this->newSkill);
        $this->newSkill = '';

        if ($skill === '' || in_array($skill, $this->skills, true) || count($this->skills) >= 12) {
            return;
        }

        $this->skills[] = $skill;
    }

    public function removeSkill(int $index): void
    {
        unset($this->skills[$index]);
        $this->skills = array_values($this->skills);
    }

    public function save(): void
    {
        $this->validate([
            'headline' => ['nullable', 'string', 'max:120'],
            'bio' => ['nullable', 'string', 'max:1000'],
            'skills' => ['array', 'max:12'],
            'skills.*' => ['string', 'max:40'],
        ]);

        // M-02: the same service, and so the same moderation gate, as the Me hub's profile editor. A held headline or
        // bio is kept but not shown to anyone else until a moderator looks.
        try {
            app(ProfileService::class)->update(auth()->user(), [
                'headline' => $this->headline,
                'bio' => $this->bio,
                'skills' => $this->skills,
            ]);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError(in_array($field, ['headline', 'bio', 'skills'], true) ? $field : 'bio', $messages[0]);
            }

            return;
        }

        $this->dispatch('saved');
    }

    public function render(): View
    {
        return view('livewire.profile.update-pulse-profile-form');
    }
}
