<?php

namespace Tests\Feature;

use App\Http\Controllers\Public\LanguageController;
use App\Services\Analytics\GeoIp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VisitorLanguageTest extends TestCase
{
    use RefreshDatabase;

    public function test_local_lookup_is_private_and_never_part_of_the_page_cache(): void
    {
        $this->mock(GeoIp::class)->shouldReceive('country')->once()->andReturn('DE');
        $this->getJson('/edition/language', ['Accept-Language' => 'de-DE,de;q=0.9,en;q=0.8'])
            ->assertOk()->assertExactJson(['language' => 'de'])
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_multilingual_choices_and_missing_geoip(): void
    {
        foreach ([['NG', ['ig_NG'], 'en'], ['NG', ['de'], 'en'], ['NG', ['yo'], 'en'], ['NE', ['ha'], 'fr'],
            [null, ['ig', 'en'], 'en'],
            ['ET', ['am'], 'en'], ['SO', ['so'], 'en'], ['SO', ['ar'], 'ar'], ['ZA', ['zu'], 'en'], ['SN', ['wo'], 'fr'],
            ['KE', ['sw'], 'en'], ['IN', ['ta'], 'en'], ['IN', ['hi'], 'hi'], ['LK', ['ta'], 'en'], ['MG', ['mg'], 'fr'], ['BY', ['be'], 'ru'], ['IE', ['ga'], 'en'],
            ['NP', ['ne'], 'en'], ['PH', ['tl'], 'en'], ['LU', ['lb'], 'fr'], ['PK', ['ur'], 'ur'],
            ['CA', ['fr_CA'], 'fr'], ['CH', ['it'], 'it'], ['BR', ['es'], 'pt'],
            ['DE', [], 'de'], [null, ['ar_EG'], 'ar'], [null, [], 'en']] as [$country, $languages, $expected]) {
            $this->assertSame($expected, LanguageController::choose($country, $languages));
        }
        foreach (config('languages.countries') as $choices) {
            $this->assertNotEmpty($choices);
            $this->assertEmpty(array_diff($choices, config('languages.available')));
        }
    }

    /** Owner's decision of 2026-12-30: the machine writes nonsense or false facts in these, and no text is better than a false one. */
    public function test_languages_the_machine_cannot_write_are_not_offered(): void
    {
        $page = $this->get('/')->assertOk()->getContent();
        $this->assertSame(1, preg_match('/data-codes="([^"]+)"/', $page, $found));
        $codes = explode(' ', $found[1]);
        $this->assertSame('en', $codes[0]);
        $this->assertContains('de', $codes);
        $out = 'ig ha yo ff wo ln lg so am xh zu tn ss ns ht ceb ilo tl ps pa gu kn ne or my km lo mn kk uz ba hy ka yi be ga gd cy br '
            .'sw mg jv su sd az ta fy lb is';
        $this->assertCount(51, $codes);
        foreach (explode(' ', $out) as $lang) {
            $this->assertNotContains($lang, $codes);
            $this->postJson('/edition/text', ['lang' => $lang, 'texts' => ['News']])->assertStatus(422);
        }
    }

    /** Owner's decision of 2026-12-22: a phone set to English shows English in every country. */
    public function test_a_reader_whose_first_language_is_english_gets_english_everywhere(): void
    {
        foreach (array_keys(config('languages.countries')) as $country) {
            $this->assertSame('en', LanguageController::choose($country, ['en_US', 'en', 'de']), $country);
        }
        $this->assertSame('de', LanguageController::choose('DE', ['de_DE', 'en']), 'English only as a second choice changes nothing');
        $this->mock(GeoIp::class)->shouldReceive('country')->andReturn('DE');
        $this->getJson('/edition/language', ['Accept-Language' => 'en-GB,en;q=0.9,de;q=0.8'])->assertExactJson(['language' => 'en']);
    }

    public function test_translation_requests_have_strict_limits_and_fail_safely(): void
    {
        foreach ([['xx', ['test']], ['en', ['test']], ['de', [str_repeat('a', 501)]],
            ['de', []], ['fr', [false]], ['de', array_fill(0, 49, 'test')]] as [$lang, $texts]) {
            $this->postJson('/edition/text', compact('lang', 'texts'))->assertStatus(422);
        }
        $this->postJson('/edition/text', ['lang' => 'de', 'texts' => ['News']])->assertStatus(503);
    }
}
