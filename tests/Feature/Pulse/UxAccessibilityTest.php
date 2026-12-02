<?php

namespace Tests\Feature\Pulse;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\LinesFixtures;
use Tests\TestCase;

/**
 * EA-5: the parts of the UX and accessibility findings a server test can hold in place. The rendered checks (contrast, target
 * size, axe) run in the `accessibility` CI job against the real pages.
 */
class UxAccessibilityTest extends TestCase
{
    use LinesFixtures;
    use RefreshDatabase;

    public function test_every_me_page_has_its_own_h1_that_names_the_tab(): void
    {
        $person = $this->person();

        foreach (['me.profile' => 'Profile', 'me.settings' => 'Settings', 'me.notifications' => 'Notifications', 'me.privacy' => 'Privacy', 'me.account' => 'Account'] as $route => $label) {
            $html = $this->actingAs($person)->get(route($route))->assertOk()->getContent();
            $this->assertMatchesRegularExpression('/<h1 class="me-title">You<span class="me-title__tab">.*?'.$label.'<\/span><\/h1>/s', $html, "{$route} should name its tab in the H1");
        }
    }

    public function test_the_match_reason_is_never_hidden_by_the_drawing_animation(): void
    {
        $css = file_get_contents(resource_path('css/pulse/kit.css'));

        $this->assertDoesNotMatchRegularExpression('/\.pk-meter\.is-pending\s+\.pk-meter__reason\s*\{[^}]*opacity:\s*0/', $css);
        $this->assertDoesNotMatchRegularExpression('/\.pk-meter\.is-pending\s+\.pk-meter__reason\s*\{[^}]*visibility:\s*hidden/', $css);
    }

    public function test_the_type_ramp_has_no_hand_typed_half_steps(): void
    {
        foreach (glob(resource_path('css/pulse/*.css')) as $file) {
            if (basename($file) === 'tokens.css') {
                continue;
            }

            $this->assertDoesNotMatchRegularExpression('/font-size:\s*(0\.6875|1\.0625|1\.1875|1\.3125|1\.375|1\.875)rem/', file_get_contents($file), basename($file).' sets a size off the ramp');
        }
    }

    public function test_the_floor_hello_shows_the_person_not_only_the_brand(): void
    {
        $person = $this->person([], ['name' => 'Naledi Fenwick']);

        $this->actingAs($person)->get(route('floor'))->assertOk()->assertSee('fl-hello__me', false)->assertSee('NF');
    }
}
