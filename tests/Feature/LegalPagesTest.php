<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * PULSE-05 (ecosystem audit, Critical): Pulse had no privacy policy, terms or cookie page, and nothing linked to one.
 * The three pages are public, carry Pulse's own wording and are linked from the footer of every public page.
 */
class LegalPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_three_legal_pages_open_signed_out_with_pulse_wording(): void
    {
        $this->get('/privacy-policy')->assertOk()->assertSee('Privacy policy')->assertSee('Information Regulator')
            ->assertSee('privacy@infodot.co.za')->assertDontSee('Edit this file');
        $this->get('/terms-of-service')->assertOk()->assertSee('Terms of service')->assertSee('You must be 18 or over')
            ->assertDontSee('Edit this file');
        $this->get('/cookies')->assertOk()->assertSee('Cookie policy')->assertSee(config('session.cookie'));
    }

    public function test_the_front_page_footer_links_all_three(): void
    {
        $this->get('/')->assertOk()
            ->assertSee('href="'.route('policy.show').'"', false)
            ->assertSee('href="'.route('terms.show').'"', false)
            ->assertSee('href="'.route('cookies').'"', false);
    }

    /** PULSE-07: people with a safety or account problem had nowhere to go. */
    public function test_the_help_page_opens_signed_out_and_is_linked_from_the_footer(): void
    {
        $this->get('/help')->assertOk()->assertSee('Help and safety')->assertSee('Block someone')
            ->assertSee('Report something')->assertSee('support@infodot.co.za')->assertSee('10111');
        $this->get('/')->assertOk()->assertSee('href="'.route('help').'"', false);
    }

    public function test_links_inside_the_legal_pages_lead_to_pages_that_exist(): void
    {
        foreach (['/privacy-policy', '/terms-of-service', '/cookies', '/help'] as $page) {
            preg_match_all('/href="(\/[a-z\-\/]*)"/', $this->get($page)->getContent(), $found);
            foreach (array_unique($found[1]) as $path) {
                $status = $this->get($path)->getStatusCode();
                $this->assertContains($status, [200, 302], "{$page} links to {$path}, which answered {$status}.");
            }
        }
    }
}
