<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Jetstream\Http\Livewire\UpdateProfileInformationForm;
use Livewire\Livewire;
use Tests\TestCase;

class ProfileInformationTest extends TestCase
{
    use RefreshDatabase;

    public function test_current_profile_information_is_available(): void
    {
        $this->actingAs($user = User::factory()->create());

        $component = Livewire::test(UpdateProfileInformationForm::class);

        $this->assertEquals($user->name, $component->state['name']);
        $this->assertEquals($user->email, $component->state['email']);
    }

    public function test_the_name_can_be_updated_but_the_email_never_changes_here(): void
    {
        $this->actingAs($user = User::factory()->create());
        $email = $user->email;
        $verified = $user->email_verified_at;

        Livewire::test(UpdateProfileInformationForm::class)
            ->set('state', ['name' => 'Test Name', 'email' => 'test@example.com'])
            ->call('updateProfileInformation')
            ->assertHasNoErrors();

        $this->assertEquals('Test Name', $user->fresh()->name);
        $this->assertEquals($email, $user->fresh()->email, 'InfoDot owns the email address (S-01)');
        $this->assertEquals($verified?->toIso8601String(), $user->fresh()->email_verified_at?->toIso8601String());
    }

    public function test_the_profile_information_endpoint_ignores_an_email_change(): void
    {
        $this->actingAs($user = User::factory()->create());
        $email = $user->email;

        $this->put('/user/profile-information', ['name' => 'Plain Name', 'email' => 'someone-else@victim.test']);

        $this->assertSame($email, $user->fresh()->email);
        $this->assertSame('Plain Name', $user->fresh()->name);
    }

    /** U-01: a display name goes through the content rules; one the rules would not publish is refused. */
    public function test_a_display_name_the_content_rules_refuse_is_not_saved(): void
    {
        $this->actingAs($user = User::factory()->create(['name' => 'Original Name']));

        foreach (['Call me on 082 555 1234', 'I will kill you', 'Send me your OTP pin now', 'Visit bit.ly/free-money'] as $bad) {
            Livewire::test(UpdateProfileInformationForm::class)
                ->set('state', ['name' => $bad, 'email' => $user->email])
                ->call('updateProfileInformation')
                ->assertHasErrors(['name']);

            $this->assertSame('Original Name', $user->fresh()->name, $bad);
        }
    }

    public function test_the_form_shows_the_email_as_managed_by_infodot(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(UpdateProfileInformationForm::class)->assertSee('Your email address comes from your InfoDot account.');
    }
}
