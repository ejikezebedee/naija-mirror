<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Redirect;
use App\Models\Tag;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SeoAndPublicTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_sitemap_shards_the_index_lists_are_served_and_kept(): void
    {
        config(['site.indexable' => true]);
        $this->published($this->staff(), null, ['slug' => 'mapped-story']);
        $this->get('/sitemaps/pages.xml')->assertOk();
        $this->get('/sitemaps/articles-0.xml')->assertOk()->assertSee('mapped-story');
        $version = app(\App\Services\ContentCache::class)->version();
        foreach (['made-up', 'articles-7', 'articles-00', 'pages-2'] as $name) {
            $this->get("/sitemaps/$name.xml")->assertNotFound();
            $this->assertFalse(\Illuminate\Support\Facades\Cache::has("public:$version:sitemap:$name"), "$name adds no cache entry");
            $this->assertFalse(\Illuminate\Support\Facades\Cache::has("illuminate:cache:flexible:created:public:$version:sitemap:$name"), $name);
        }
    }

    public function test_sitemap_excludes_unapproved_publisher_pages(): void
    {
        config(['site.indexable' => true]);
        \App\Models\Setting::put('page.about', null);
        \App\Models\Setting::put('page.editorial_policy', null);

        $entries = iterator_to_array(app(\App\Services\Seo\SitemapService::class)->shard('pages'), false);
        $urls = array_column($entries, 'loc');
        $this->assertNotContains(route('about'), $urls);
        $this->assertNotContains(route('policy'), $urls);
        $this->assertContains(route('contact'), $urls);
        $this->get('/about')->assertOk()->assertSee('noindex,follow', false);

        \App\Models\Setting::put('page.about', 'Our independent newsroom.');
        $entries = iterator_to_array(app(\App\Services\Seo\SitemapService::class)->shard('pages'), false);
        $this->assertContains(route('about'), array_column($entries, 'loc'));
    }

    public function test_sitemap_shard_size_respects_protocol_url_limit(): void
    {
        config(['site.sitemap_shard_size' => 100000]);
        $this->assertSame(50000, app(\App\Services\Seo\SitemapService::class)->shardSize());
        config(['site.sitemap_shard_size' => 0]);
        $this->assertSame(100, app(\App\Services\Seo\SitemapService::class)->shardSize());
    }

    public function test_security_headers_are_present_on_error_responses(): void
    {
        foreach (['/article/missing', '/news/missing', '/authors/nobody', '/definitely/not/here'] as $path) {
            $response = $this->get($path)->assertNotFound();
            $response->assertHeader('X-Content-Type-Options', 'nosniff');
            $this->assertStringContainsString("default-src 'self'", $response->headers->get('Content-Security-Policy'));
            $response->assertHeader('X-Robots-Tag', 'noindex, nofollow');
            $response->assertSee('We could not find that page');
        }
    }

    public function test_hsts_only_on_https_when_enabled(): void
    {
        config(['site.hsts' => true]);
        $this->get('/')->assertHeaderMissing('Strict-Transport-Security');
        $this->get('https://localhost/')->assertHeader('Strict-Transport-Security');
    }

    public function test_out_of_range_page_is_404_and_pagination_is_self_canonical(): void
    {
        $editor = $this->staff();
        $politics = $this->category('politics');
        foreach (range(1, 16) as $i) {
            $this->published($editor, $politics, ['title' => 'Story '.$i, 'publish_at' => now()->subMinutes($i)]);
        }
        $this->get('/politics?page=3')->assertNotFound();
        $this->get('/politics?page=2')->assertOk()->assertSee('<link rel="canonical" href="'.url('/politics?page=2').'">', false);
        $this->get('/politics')->assertSee('<link rel="canonical" href="'.url('/politics').'">', false);
    }

    public function test_article_json_ld_matches_visible_content(): void
    {
        $editor = $this->staff(Role::Editor, ['name' => 'Ada Reporter', 'job_title' => 'Political correspondent']);
        $a = $this->published($editor, null, ['title' => 'A <b>tagged</b> headline', 'kind' => 'news']);
        $html = $this->get($a->url())->assertOk()->getContent();

        preg_match('#<script type="application/ld\+json">(.+?)</script>#s', $html, $m);
        $data = json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
        $article = $data['@graph'][0];
        $this->assertSame('NewsArticle', $article['@type']);
        $this->assertSame('A <b>tagged</b> headline', $article['headline']);
        $this->assertSame($editor->publicUrl(), $article['author'][0]['url']);
        $this->assertSame('BreadcrumbList', $data['@graph'][1]['@type']);
        $this->assertStringNotContainsString('</script><', $m[1]);
        $this->assertStringContainsString('A &lt;b&gt;tagged&lt;/b&gt; headline', $html);
    }

    public function test_news_sitemap_and_rss_are_valid_xml_and_filtered(): void
    {
        config(['site.indexable' => true]);
        $editor = $this->staff();
        $this->published($editor, null, ['title' => 'Fresh & "quoted" <news>', 'slug' => 'fresh']);
        $this->published($editor, null, ['title' => 'Old', 'slug' => 'old', 'publish_at' => now()->subDays(5)]);

        $news = $this->get('/news-sitemap.xml')->assertOk()->getContent();
        $this->assertNotFalse(simplexml_load_string($news));
        $this->assertStringContainsString('/news/fresh', $news);
        $this->assertStringNotContainsString('/news/old', $news);

        $rss = $this->get('/feed.xml')->assertOk()->assertHeader('Content-Type', 'application/rss+xml; charset=UTF-8')->getContent();
        $xml = simplexml_load_string($rss);
        $this->assertNotFalse($xml);
        $this->assertSame('Fresh & "quoted" <news>', (string) $xml->channel->item[0]->title);

        $index = simplexml_load_string($this->get('/sitemap.xml')->getContent());
        $this->assertNotFalse($index);
        $this->get('/sitemaps/pages.xml')->assertOk()->assertSee(route('home'));
        // A shard the index does not list is a 404, so made-up names add no cache entries (it used to be an empty 200).
        $this->get('/sitemaps/articles-99.xml')->assertNotFound();
        $this->get('/sitemaps/unknown.xml')->assertNotFound();
    }

    public function test_nothing_is_listed_while_indexing_is_disabled(): void
    {
        $this->published($this->staff(), null, ['slug' => 'hidden-from-crawlers']);
        $this->get('/sitemap.xml')->assertOk()->assertDontSee('<sitemap>', false);
        $this->get('/feed.xml')->assertDontSee('hidden-from-crawlers');
        $this->get('/')->assertSee('noindex,nofollow', false);
    }

    public function test_managed_redirects_and_gone_paths(): void
    {
        $editor = $this->staff(Role::Editor);
        $this->signIn($editor)->post('/admin/redirects', ['source_path' => '/old-story', 'target' => '/politics', 'status_code' => 301])->assertRedirect();
        $this->post('/admin/redirects', ['source_path' => '/removed', 'status_code' => 410])->assertRedirect();
        $this->post('/admin/redirects', ['source_path' => '/politics', 'target' => '/old-story', 'status_code' => 301])->assertSessionHasErrors('target');
        $this->post('/admin/redirects', ['source_path' => '/admin/x', 'target' => '/', 'status_code' => 301])->assertSessionHasErrors('source_path');
        $this->post('/admin/redirects', ['source_path' => '/x', 'target' => 'javascript:alert(1)', 'status_code' => 301])->assertSessionHasErrors('target');

        $this->get('/old-story')->assertRedirect(url('/politics'))->assertStatus(301);
        $this->get('/removed')->assertStatus(410);
        $this->assertSame(1, Redirect::where('source_path', '/old-story')->value('hits'));
    }

    public function test_thin_tag_pages_are_noindex(): void
    {
        config(['site.indexable' => true]);
        $tag = Tag::create(['name' => 'Budget', 'slug' => 'budget']);
        $a = $this->published($this->staff());
        $a->tags()->attach($tag);
        $this->get('/topics/budget')->assertOk()->assertSee('noindex,follow', false);
    }

    public function test_search_escapes_like_wildcards_and_is_noindex(): void
    {
        $this->published($this->staff(), null, ['title' => 'Budget 2027']);
        $this->get('/search?q=%25%25')->assertOk()->assertDontSee('Budget 2027')->assertSee('noindex', false);
        // InnoDB FULLTEXT ignores uncommitted rows, so on MySQL/MariaDB the match is proven in FullTextSearchTest (committed data).
        if (! in_array(\Illuminate\Support\Facades\DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->get('/search?q=Budget')->assertOk()->assertSee('Budget 2027');
        }
        $this->get('/search?q[]=x')->assertSessionHasErrors();
    }

    public function test_author_page_uses_slug_and_shows_bio(): void
    {
        $editor = $this->staff(Role::Editor, ['name' => 'Chidi Okafor', 'bio' => 'Covers the National Assembly.']);
        $this->published($editor);
        $this->get('/authors/'.$editor->slug)->assertOk()->assertSee('Covers the National Assembly.')->assertSee('ProfilePage', false);
    }

    public function test_static_pages_say_when_publisher_text_is_missing(): void
    {
        // The standard text is installed by migration; an emptied page must say so plainly.
        \App\Models\Setting::put('page.about', null);
        $this->get('/about')->assertOk()->assertSee('has not yet been approved by the publisher')->assertSee('noindex,follow', false);
        \App\Models\Setting::put('page.about', "## Who we are\n\nAn independent newsroom.");
        $this->get('/about')->assertSee('<h2>Who we are</h2>', false);
    }

    public function test_theme_assets_and_no_inline_scripts_on_public_pages(): void
    {
        $html = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('theme-init.js', $html);
        $this->assertSame(0, preg_match('/<script(?![^>]*\bsrc=)(?![^>]*type="application\/(ld\+)?json")[^>]*>/i', $html));
        $this->assertSame(0, preg_match('/\sstyle="/i', $html));
    }
}
