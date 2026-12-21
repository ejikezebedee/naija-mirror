<?php

namespace Tests\Feature;

use App\Http\Controllers\Public\LanguageController;
use App\Services\Analytics\GeoIp;
use Tests\TestCase;

class VisitorLanguageTest extends TestCase
{
    public function test_local_lookup_is_private_and_never_part_of_the_page_cache(): void
    {
        $this->mock(GeoIp::class)->shouldReceive('country')->once()->andReturn('DE');
        $this->getJson('/edition/language', ['Accept-Language' => 'de-DE,de;q=0.9,en;q=0.8'])
            ->assertOk()->assertExactJson(['language' => 'de'])
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_multilingual_choices_and_missing_geoip(): void
    {
        foreach ([['NG', ['ig_NG'], 'ig'], ['NG', ['de'], 'en'], ['NG', ['yo'], 'yo'],
            ['CA', ['fr_CA'], 'fr'], ['CH', ['it'], 'it'], ['BR', ['es'], 'pt'],
            ['DE', [], 'de'], [null, ['ar_EG'], 'ar'], [null, [], 'en']] as [$country, $languages, $expected]) {
            $this->assertSame($expected, LanguageController::choose($country, $languages));
        }
        foreach (config('languages.countries') as $choices) {
            $this->assertEmpty(array_diff($choices, config('languages.available')));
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
