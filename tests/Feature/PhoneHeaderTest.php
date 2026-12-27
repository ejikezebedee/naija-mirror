<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The phone header (comparison of 2026-12-25): logo, YouTube, Search and Menu in one row, then the sections. The rest of
 * the header (rooms, search box, sub-sections, language, account) opens with Menu. Without JavaScript nothing is hidden.
 */
class PhoneHeaderTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_menu_and_search_buttons_are_named_and_say_what_they_open(): void
    {
        $this->category('politics');
        $html = $this->get('/')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('~<header[^>]*id="site-header"~', $html);
        $this->assertMatchesRegularExpression('~<button type="button" class="site-menu-button" data-site-menu aria-expanded="false" aria-controls="site-header"~', $html);
        $this->assertMatchesRegularExpression('~<a class="site-search-button" href="'.preg_quote(route('search'), '~').'" data-site-search aria-label="Search"~', $html);
    }

    public function test_what_the_menu_opens_comes_after_its_button(): void
    {
        $this->category('politics');
        $html = $this->get('/')->assertOk()->getContent();
        foreach (['class="topline"', 'class="rooms"', 'class="nav nav-rows"', 'class="subline"', 'id="mirror-languages"'] as $part) {
            $this->assertGreaterThan(strpos($html, 'data-site-menu'), strpos($html, $part), $part);
        }
    }

    public function test_parts_are_hidden_only_when_the_script_that_opens_them_runs(): void
    {
        $css = (string) file_get_contents(public_path('assets/network.css'));
        preg_match_all('~^(.*)\{display:none!important\}$~m', $css, $rules);
        $hiding = array_values(array_filter($rules[1], fn (string $r) => str_contains($r, '.site-header')));
        $this->assertCount(1, $hiding);
        $this->assertStringStartsWith('.js .site-header:not(.is-open) ', $hiding[0]);
        foreach (['.topline', '.rooms', '.subline', '.nav-secondary', '#mirror-languages'] as $part) {
            $this->assertStringContainsString($part, $hiding[0]);
        }
        // A page that is translated by itself keeps its warning and the way back to the original in sight.
        $this->assertStringContainsString('.js:not(:lang(en)) .mirror-edition .site-header:not(.is-open) #mirror-languages:not([hidden]){display:contents!important', $css);
        // Without a working site.js nothing may stay hidden behind a dead button.
        $this->assertStringContainsString("classList.remove('js')", (string) file_get_contents(public_path('assets/theme-init.js')));
        $this->assertStringContainsString("classList.add('js')", (string) file_get_contents(public_path('assets/theme-init.js')));
        $this->assertStringContainsString('data-site-menu', (string) file_get_contents(public_path('assets/site.js')));
    }
}
