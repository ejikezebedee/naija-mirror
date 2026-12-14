<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Tag;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Owner instruction of 2026-12-13: search visibility is separate from editorial distribution. "Don't show in Google"
 * (Article::$indexable false) controls the page's robots tag and keeps the address out of everything given to search
 * engines (the sitemap index, its shards, the news sitemap and the search feed /feed-index.xml). It does not take an
 * otherwise public story out of the reader feed (/feed.xml) or Related Reporting. Stories that are not public (draft,
 * in review, scheduled for later, embargoed, archived) appear in none of them.
 */
class SearchVisibilityTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: Article, 1: Article, 2: array<string, Article>} the public story, the noindex story, the hidden ones */
    private function stories(): array
    {
        config(['site.indexable' => true]);
        $editor = $this->staff();
        $politics = $this->category();
        $tag = Tag::create(['name' => 'Enugu', 'slug' => 'enugu']);
        $public = $this->published($editor, $politics, ['slug' => 'open-story', 'title' => 'Open story', 'publish_at' => now()->subMinutes(5)]);
        $noindex = $this->published($editor, $politics, ['slug' => 'quiet-story', 'title' => 'Quiet story', 'indexable' => false]);
        $hidden = [
            'draft' => $this->article($editor, $politics, ['slug' => 'hidden-draft']),
            'review' => $this->article($editor, $politics, ['slug' => 'hidden-review', 'status' => 'review']),
            'scheduled' => $this->article($editor, $politics, ['slug' => 'hidden-scheduled', 'status' => 'scheduled', 'publish_at' => now()->addHour()]),
            'embargoed' => $this->article($editor, $politics, ['slug' => 'hidden-embargoed', 'status' => 'published', 'publish_at' => now()->subHour(), 'embargo_until' => now()->addHour()]),
            'unpublished' => $this->article($editor, $politics, ['slug' => 'hidden-unpublished', 'status' => 'archived', 'publish_at' => now()->subDay()]),
        ];
        foreach ([$public, $noindex, ...array_values($hidden)] as $article) {
            $article->tags()->attach($tag);
        }

        return [$public, $noindex, $hidden];
    }

    /** @return array<string, string> what search engines are given, by name */
    private function searchOutputs(): array
    {
        $outputs = ['sitemap index' => $this->get('/sitemap.xml')->assertOk()->getContent()];
        foreach (['pages', 'articles-0'] as $shard) {
            $outputs['sitemap '.$shard] = $this->get('/sitemaps/'.$shard.'.xml')->assertOk()->getContent();
        }

        return $outputs + [
            'news sitemap' => $this->get('/news-sitemap.xml')->assertOk()->getContent(),
            'search feed' => $this->get('/feed-index.xml')->assertOk()->getContent(),
        ];
    }

    public function test_a_noindex_story_is_kept_from_search_engines_but_not_from_readers(): void
    {
        [$public, $noindex] = $this->stories();

        foreach ($this->searchOutputs() as $where => $output) {
            $this->assertStringNotContainsString('/news/quiet-story', $output, 'a noindex story is listed in the '.$where);
        }
        $this->assertStringContainsString('/news/open-story', $this->get('/sitemaps/articles-0.xml')->getContent());
        $this->assertStringContainsString('/news/open-story', $this->get('/news-sitemap.xml')->getContent());
        $this->assertStringContainsString('/news/open-story', $this->get('/feed-index.xml')->getContent());

        // Its own page tells search engines not to index it ...
        $this->get($noindex->url())->assertOk()->assertSee('<meta name="robots" content="noindex,nofollow">', false);
        // ... but readers still find it in the reader feed and in Related Reporting under other stories.
        $feed = $this->get('/feed.xml')->assertOk()->getContent();
        $this->assertStringContainsString('/news/quiet-story', $feed);
        $this->assertStringContainsString('/news/open-story', $feed);
        $this->get($public->url())->assertOk()->assertSee('/news/quiet-story', false);
    }

    public function test_stories_that_are_not_public_appear_nowhere(): void
    {
        [$public, , $hidden] = $this->stories();

        $outputs = $this->searchOutputs() + [
            'reader feed' => $this->get('/feed.xml')->assertOk()->getContent(),
            'related reporting' => $this->get($public->url())->assertOk()->getContent(),
            'public API list' => $this->getJson('/api/v1/articles')->assertOk()->getContent(),
        ];
        foreach ($hidden as $state => $article) {
            foreach ($outputs as $where => $output) {
                $this->assertStringNotContainsString($article->slug, $output, 'a '.$state.' story leaked through the '.$where);
            }
        }
    }

    public function test_robots_txt_lists_only_the_sitemaps_and_the_two_feeds_name_themselves(): void
    {
        config(['site.indexable' => true]);
        $robots = $this->get('/robots.txt')->assertOk()->getContent();
        $this->assertSame(['Sitemap: '.route('sitemap'), 'Sitemap: '.route('sitemap.news')], array_values(preg_grep('/^Sitemap:/', explode("\n", $robots))));
        $this->assertStringNotContainsString('feed', $robots);

        $this->assertSame(route('feed'), (string) simplexml_load_string($this->get('/feed.xml')->getContent())->channel->children('http://www.w3.org/2005/Atom')->link->attributes()['href']);
        $this->assertSame(route('feed.search'), (string) simplexml_load_string($this->get('/feed-index.xml')->getContent())->channel->children('http://www.w3.org/2005/Atom')->link->attributes()['href']);
    }

    public function test_while_the_site_is_not_indexable_both_feeds_are_empty(): void
    {
        $this->published($this->staff(), null, ['slug' => 'staging-story']);
        $this->get('/feed.xml')->assertOk()->assertDontSee('staging-story');
        $this->get('/feed-index.xml')->assertOk()->assertDontSee('staging-story');
    }
}
