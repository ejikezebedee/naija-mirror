<?php

namespace Tests\Feature\Politics;

use App\Support\PoliticsSitemap;

class SitemapTest extends PoliticsTestCase
{
    public function test_sitemap_includes_only_public_records(): void
    {
        $country = $this->country();
        $live = $this->makeLive($this->party(['country_id' => $country->id, 'name' => 'Test Party Visible']));
        $draft = $this->party(['country_id' => $country->id, 'name' => 'Test Party Hidden']);
        $election = $this->election(['country_id' => $country->id, 'name' => 'Test Election Draft']);

        $locs = array_column(iterator_to_array(PoliticsSitemap::urls(), false), 'loc');

        $this->assertContains(route('politics.data'), $locs);
        $this->assertContains($country->url(), $locs);
        $this->assertContains($live->url(), $locs);
        $this->assertNotContains($draft->url(), $locs);
        $this->assertNotContains($election->url(), $locs);
    }

    public function test_entries_carry_lastmod_for_records(): void
    {
        $live = $this->makeLive($this->party());

        $entry = collect(PoliticsSitemap::urls())->firstWhere('loc', $live->url());

        $this->assertInstanceOf(\DateTimeInterface::class, $entry['lastmod']);
    }
}
