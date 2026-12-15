<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\ArticleSource;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * MV-10 on the pages whose text staff type in Admin → Settings (About, Editorial policy, Privacy notice, Corrections
 * policy). Like a live update, a fact check's claim and a profile link, that text never links to a movement's website or
 * to the page of a source a story shows unlinked, and never shows such an address: a link becomes its plain words, an
 * address becomes "[address not shown]" (ReaderText::WITHHELD_ADDRESS). Ordinary links are untouched.
 */
class StaffPageTextTest extends TestCase
{
    use RefreshDatabase;

    private const PAGES = [
        'page.about' => '/about',
        'page.editorial_policy' => '/editorial-policy',
        'page.privacy' => '/privacy',
        'page.corrections_policy' => '/corrections',
    ];

    public function test_a_link_to_a_known_movement_website_is_shown_as_plain_words_on_every_staff_typed_page(): void
    {
        foreach (self::PAGES as $key => $path) {
            Setting::put($key, 'Read [their own account](https://www.ipob.org/about) and [the census](https://example.com/census).');
            $html = (string) $this->get($path)->assertOk()->getContent();

            $this->assertStringNotContainsString('ipob.org', $html, $path);
            $this->assertStringContainsString('Read their own account and', $html, $path);
            $this->assertStringContainsString('href="https://example.com/census"', $html, $path.': an ordinary link stays a link');
        }
    }

    public function test_an_address_written_as_text_is_not_shown(): void
    {
        Setting::put('page.about', "We never link ipob.org or www.radiobiafra.co.\n\nWe do link [our sources](https://example.com/sources).");
        $html = (string) $this->get('/about')->assertOk()->getContent();

        $this->assertStringNotContainsString('ipob.org', $html);
        $this->assertStringNotContainsString('radiobiafra.co', $html);
        $this->assertStringContainsString('We never link [address not shown] or [address not shown].', $html);
        $this->assertStringContainsString('href="https://example.com/sources"', $html);
    }

    public function test_an_address_written_across_formatting_is_read_as_drawn(): void
    {
        Setting::put('page.about', "Their site, *ipob*.org, is not linked.\n\nThis paragraph stays.");
        $html = (string) $this->get('/about')->assertOk()->getContent();

        $this->assertStringNotContainsString('ipob', $html);
        $this->assertStringContainsString(e(\App\Services\Newsroom\ReaderText::WITHHELD_NOTE), $html);
        $this->assertStringContainsString('This paragraph stays.', $html);
    }

    public function test_a_website_marked_as_a_movements_on_any_story_is_not_linked_either(): void
    {
        $story = $this->published($this->staff(Role::Editor), $this->category('business'), ['slug' => 'statement-story']);
        ArticleSource::create(['article_id' => $story->id, 'title' => 'Statement', 'url' => 'https://www.marked-movement.net/statement', 'publisher' => 'A movement',
            'source_type' => 'movement_statement', 'on_movement_site' => true, 'position' => 1]);
        Setting::put('page.editorial_policy', 'An example: [a statement](https://marked-movement.net/other-statement) we quote but never link.');

        $html = (string) $this->get('/editorial-policy')->assertOk()->getContent();

        $this->assertStringNotContainsString('marked-movement.net', $html);
        $this->assertStringContainsString('An example: a statement we quote but never link.', $html);
    }
}
