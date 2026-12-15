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
        $this->getJson('/edition/language', ['Accept-Language' => 'en-US'])
            ->assertOk()->assertExactJson(['language' => 'de'])
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_multilingual_choices_and_missing_geoip(): void
    {
        foreach ([['NG', ['ig_NG'], 'ig'], ['NG', ['de'], 'en'], ['NG', ['yo'], 'yo'],
            ['CA', ['fr_CA'], 'fr'], ['CH', ['it'], 'it'], ['BR', ['en'], 'pt'],
            ['DE', [], 'de'], [null, ['ar_EG'], 'ar'], [null, [], 'en']] as [$country, $languages, $expected]) {
            $this->assertSame($expected, LanguageController::choose($country, $languages));
        }
        foreach (config('languages.countries') as $choices) {
            $this->assertEmpty(array_diff($choices, config('languages.available')));
        }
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
