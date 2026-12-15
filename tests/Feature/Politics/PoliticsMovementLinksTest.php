<?php

namespace Tests\Feature\Politics;

use App\Models\ArticleSource;
use App\Models\DataSource;
use App\Models\PoliticalFigure;

/**
 * MV-10 in the political database: an address staff typed for a record (a figure's or party's official website, a
 * source, a result's or bill event's source) is shown as a link only when the site's list allows it (the one staff
 * profile links and staff-typed pages use: StaffPageText). A movement's website, or one marked as a movement's on any
 * story, is shown as plain words and its address is never printed.
 */
class PoliticsMovementLinksTest extends PoliticsTestCase
{
    private function figure(string $name, array $attributes = []): PoliticalFigure
    {
        $figure = new PoliticalFigure($attributes + ['country_id' => $this->country()->id, 'name' => $name]);
        $figure->slug = PoliticalFigure::uniqueSlug($name);
        $figure->status = 'draft';
        $figure->save();

        return $this->makeLive($figure);
    }

    public function test_a_figures_official_website_on_a_movement_site_is_not_linked_or_shown(): void
    {
        $figure = $this->figure('Test Person Alpha', ['official_url' => 'https://www.ipob.org/leader']);
        $plain = $this->figure('Test Person Beta', ['official_url' => 'https://example.com/beta']);

        $html = (string) $this->get($figure->url())->assertOk()->getContent();
        $this->assertStringNotContainsString('ipob.org', $html);
        $this->get($plain->url())->assertOk()->assertSee('href="https://example.com/beta"', false);
    }

    public function test_a_party_and_a_source_on_a_movement_site_are_not_linked_or_shown(): void
    {
        $party = $this->party(['name' => 'Test Party Alpha', 'official_url' => 'https://radiobiafra.co/party'], true);
        $source = new DataSource(['source_name' => 'Their statement', 'url' => 'https://www.ipob.org/statement', 'retrieved_on' => '2026-01-15']);
        $source->sourceable()->associate($party);
        $source->save();

        $html = (string) $this->get($party->url())->assertOk()->getContent();
        $this->assertStringNotContainsString('radiobiafra.co', $html);
        $this->assertStringNotContainsString('ipob.org', $html);
        $this->assertStringContainsString('Their statement', $html, 'the source is still named, as plain words');
        $this->assertStringContainsString('href="https://example.invalid/source"', $html, 'an ordinary source stays a link');
    }

    public function test_a_website_marked_as_a_movements_on_a_story_is_not_linked_either(): void
    {
        $story = $this->published($this->staff(), $this->category('business'), ['slug' => 'statement-story']);
        ArticleSource::create(['article_id' => $story->id, 'title' => 'Statement', 'url' => 'https://www.marked-movement.net/statement', 'publisher' => 'A movement',
            'source_type' => 'movement_statement', 'on_movement_site' => true, 'position' => 1]);
        $figure = $this->figure('Test Person Gamma', ['official_url' => 'https://marked-movement.net/gamma']);

        $this->get($figure->url())->assertOk()->assertDontSee('marked-movement.net');
    }
}
