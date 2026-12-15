<?php

namespace Tests\Feature\Politics;

use App\Models\Legislation;
use App\Support\PoliticsSitemap;
use App\Support\Robots;

/**
 * SEO programme, Phase 2: the political database's reference pages are kept out of Google (noindex) and out of the
 * sitemaps while they are empty, and are indexed and listed as soon as they show one verified, published record.
 */
class PoliticsIndexingTest extends PoliticsTestCase
{
    private function robotsOf(string $url): string
    {
        preg_match('/<meta name="robots" content="([^"]*)">/', (string) $this->get($url)->assertOk()->getContent(), $m);

        return $m[1] ?? '';
    }

    /** @return list<string> */
    private function sitemapLocs(): array
    {
        return array_column(iterator_to_array(PoliticsSitemap::urls(), false), 'loc');
    }

    /** @return list<string> */
    private function sitemapIndex(): array
    {
        $index = simplexml_load_string((string) $this->get('/sitemap.xml')->assertOk()->getContent());
        $this->assertNotFalse($index);

        return array_map(fn ($s) => (string) $s->loc, iterator_to_array($index->sitemap, false));
    }

    public function test_an_empty_political_database_is_not_advertised_in_the_sitemap_index(): void
    {
        config(['site.indexable' => true]);

        $this->assertSame([], $this->sitemapLocs());
        $this->assertNotContains(url('/sitemaps/politics.xml'), $this->sitemapIndex());
        $this->assertContains(url('/sitemaps/pages.xml'), $this->sitemapIndex());
    }

    public function test_one_verified_party_makes_the_hub_indexable_and_listed(): void
    {
        config(['site.indexable' => true]);
        $party = $this->party(live: true);

        $this->assertSame(Robots::INDEX, $this->robotsOf('/politics/data'));
        $locs = $this->sitemapLocs();
        $this->assertContains(route('politics.data'), $locs);
        $this->assertContains($party->url(), $locs);
        // No bill yet: the legislation list stays out.
        $this->assertSame('noindex,follow', $this->robotsOf('/politics/data/legislation'));
        $this->assertNotContains(route('politics.data.legislation'), $locs);

        $this->assertContains(url('/sitemaps/politics.xml'), $this->sitemapIndex());
        $shard = (string) $this->get('/sitemaps/politics.xml')->assertOk()->getContent();
        $this->assertStringContainsString('<loc>'.route('politics.data').'</loc>', $shard);
    }

    public function test_one_live_bill_makes_the_legislation_list_indexable_and_listed(): void
    {
        config(['site.indexable' => true]);
        $bill = new Legislation(['country_id' => $this->country()->id, 'title' => 'Test Bill Alpha', 'current_stage' => 'introduced']);
        $bill->slug = Legislation::uniqueSlug($bill->title);
        $bill->status = 'draft';
        $bill->save();

        // A draft bill counts for nothing.
        $this->assertSame('noindex,follow', $this->robotsOf('/politics/data/legislation'));
        $this->assertNotContains(route('politics.data.legislation'), $this->sitemapLocs());

        $this->makeLive($bill);
        $this->assertSame(Robots::INDEX, $this->robotsOf('/politics/data/legislation'));
        $this->assertSame(Robots::INDEX, $this->robotsOf('/politics/data'));
        $locs = $this->sitemapLocs();
        $this->assertContains(route('politics.data.legislation'), $locs);
        $this->assertContains(route('politics.data'), $locs);
        $this->assertContains($bill->url(), $locs);
    }
}
