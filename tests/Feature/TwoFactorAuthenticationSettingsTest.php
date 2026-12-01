<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Features;
use Tests\TestCase;

/**
 * S-05: Pulse offers no local two-factor. People sign in through InfoDot, and InfoDot's two-factor applies; a sign-in
 * through InfoDot never met the local challenge, so offering it here only suggested protection it did not give.
 */
class TwoFactorAuthenticationSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_local_two_factor_is_not_a_feature(): void
    {
        $this->assertFalse(Features::canManageTwoFactorAuthentication());
        $this->assertFalse(Features::enabled(Features::twoFactorAuthentication()));
    }

    public function test_the_two_factor_routes_are_gone(): void
    {
        $this->assertFalse(Route::has('two-factor.login'));
        $this->assertFalse(Route::has('two-factor.enable'));

        $this->actingAs(User::factory()->create())->post('/user/two-factor-authentication')->assertNotFound();
    }
}
