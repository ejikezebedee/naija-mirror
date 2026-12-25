<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Correction;
use App\Models\PodcastAudio;
use App\Models\Tag;
use App\Models\User;
use App\Services\ContentCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Links readers get around a story: the podcast links in the menus (only once there is an episode), "Most read" under a
 * story (the front page's ranking) and "Add to favorites on Google" beside the share links.
 */
class ReaderPageLinksTest extends TestCase
{
    use RefreshDatabase;

    private User $author;

    protected function setUp(): void
    {
        parent::setUp();
        $this->author = $this->staff();
    }

    private function episode(): Article
    {
        $audio = PodcastAudio::query()->create(['uuid' => (string) Str::uuid(), 'path' => 'podcast/episode.mp3', 'original_name' => 'episode.mp3', 'mime' => 'audio/mpeg',
            'size' => 1000, 'duration_seconds' => 60, 'sha256' => str_repeat('a', 64), 'scan_status' => 'clean', 'uploaded_by' => $this->author->id]);

        return $this->published($this->author, null, ['title' => 'Lagos traffic, explained', 'slug' => 'lagos-traffic', 'kind' => 'podcast', 'audio_id' => $audio->id]);
    }

    /** @param array<string, mixed> $attributes */
    private function read(string $slug, int $readers, int $bots = 0, array $attributes = []): Article
    {
        $story = $this->published($this->author, null, $attributes + ['title' => 'Story '.$slug, 'slug' => $slug]);
        DB::table('article_views')->insert(['article_id' => $story->id, 'day' => now()->toDateString(), 'views' => $readers + $bots, 'bot_views' => $bots]);

        return $story;
    }

    /** @return list<string> the headlines in the "Most read" block of a story page */
    private function mostRead(string $html): array
    {
        if (preg_match('~<section class="most-read"[^>]*>(.*?)</section>~s', $html, $m) !== 1) {
            return [];
        }
        preg_match_all('~<li><a href="[^"]+">([^<]+)</a></li>~', $m[1], $titles);
        $this->assertSame('Most read', trim(strip_tags((string) preg_replace('~<ul.*~s', '', $m[1]))), 'no numbers, no claim beside the title');
        // Stories are left out here, so a counted list would call another story "number 1" than the front page does.
        $this->assertStringContainsString('<ul class="ranked-list unnumbered" role="list">', $m[1]);

        return $titles[1];
    }

    public function test_the_menus_link_to_the_podcast_page_only_while_there_is_an_episode(): void
    {
        $hub = 'href="'.route('podcast').'"';
        foreach (['/', '/about', '/podcast', '/sections'] as $path) {
            $html = $this->get($path)->assertOk()->getContent();
            $this->assertStringNotContainsString('listen-link', $html, $path);
            preg_match('~<header class="wrap site-header"[^>]*>.*?</header>~s', $html, $header);
            preg_match('~<footer.*?</footer>~s', $html, $footer);
            $this->assertStringNotContainsString($hub, $header[0].$footer[0], $path);
        }
        // The page of all sections lists the same menus.
        $this->get('/sections')->assertDontSee($hub, false);

        // Publishing an episode shows the links at once; taking it down removes them.
        $episode = $this->episode();
        $html = $this->get('/about')->assertOk()->assertSee('<a class="listen-link" '.$hub.'>Listen</a>', false)->getContent();
        $this->assertMatchesRegularExpression('~<nav aria-label="Footer sections".*?'.preg_quote($hub, '~').'>Podcast</a>.*?</nav>~s', $html);
        $this->get('/podcast')->assertOk()->assertSee('data-nav-sub="more"', false);
        $this->assertMatchesRegularExpression('~<div class="sections-index">.*?'.preg_quote($hub, '~').'>Podcast</a>.*?<footer~s', $this->get('/sections')->assertOk()->getContent());

        $episode->forceFill(['status' => 'draft'])->save();
        $this->get('/about')->assertOk()->assertDontSee('listen-link', false);
    }

    public function test_the_podcast_check_costs_no_query_on_the_next_page(): void
    {
        $this->get('/about')->assertOk();
        DB::enableQueryLog();
        $this->get('/about')->assertOk();
        $this->assertStringNotContainsString('audio_id', implode("\n", array_column(DB::getQueryLog(), 'query')));
    }

    public function test_most_read_under_a_story_is_the_front_page_ranking_without_this_story_and_its_related_ones(): void
    {
        $topic = Tag::query()->create(['name' => 'Budget', 'slug' => 'budget']);
        $economy = $this->category('economy');
        $culture = $this->category('culture');
        $story = $this->read('being-read', 900, 0, ['category_id' => $economy->id]);
        $related = $this->read('related-one', 800, 0, ['category_id' => $economy->id]);
        $story->tags()->attach($topic);
        $related->tags()->attach($topic);
        foreach (range(1, 7) as $i) {
            $this->read('top-'.$i, 100 - $i, 0, ['category_id' => $culture->id]);
        }
        $this->read('robots-only', 0, 5000, ['category_id' => $culture->id]);
        $this->read('withdrawn', 700, 0, ['category_id' => $culture->id, 'status' => 'archived']);
        $this->read('paid-post', 600, 0, ['category_id' => $culture->id, 'kind' => 'sponsored', 'sponsor' => 'Acme']);
        app(ContentCache::class)->bump();

        $html = $this->get($story->url())->assertOk()->getContent();
        $this->assertSame(['Story top-1', 'Story top-2', 'Story top-3', 'Story top-4', 'Story top-5'], $this->mostRead($html));
        $this->assertGreaterThan(strpos($html, 'Related reporting'), strpos($html, 'class="most-read"'), 'after the related stories');
        // On another story the first one takes its place again.
        $this->assertContains('Story being-read', $this->mostRead($this->get(route('article', 'top-1'))->assertOk()->getContent()));

        // The ranking is kept: the next story page does not count the readings again.
        DB::enableQueryLog();
        $this->get(route('article', 'top-2'))->assertOk();
        $this->assertStringNotContainsString('SUM(views', implode("\n", array_column(DB::getQueryLog(), 'query')));
    }

    public function test_retracted_stories_are_never_listed_as_most_read_and_noindexed_ones_not_under_a_story(): void
    {
        $culture = $this->category('culture');
        $story = $this->read('being-read', 9, 0, ['category_id' => $this->category('economy')->id]);
        foreach (['one', 'two', 'three'] as $i => $slug) {
            $this->read($slug, 8 - $i, 0, ['category_id' => $culture->id]);
        }
        $false = $this->read('false-claim', 900, 0, ['category_id' => $culture->id]);
        $corrected = $this->read('corrected', 800, 0, ['category_id' => $culture->id]);
        $this->read('kept-out-of-search', 700, 0, ['category_id' => $culture->id, 'indexable' => false]);
        foreach ([[$false, 'retraction'], [$corrected, 'correction']] as [$article, $type]) {
            Correction::query()->create(['article_id' => $article->id, 'user_id' => $this->author->id, 'type' => $type, 'note' => 'The claim was wrong.', 'published_at' => now()]);
        }
        app(ContentCache::class)->bump();

        // A bare headline cannot say "Retracted", so it would spread the false claim.
        $this->assertSame(['Story corrected', 'Story one', 'Story two', 'Story three'], $this->mostRead($this->get($story->url())->assertOk()->getContent()));
        $this->assertSame(1, preg_match('~<ol class="ranked-list".*?</ol>~s', $this->get('/')->assertOk()->assertSee('data-area="Home: Most read"', false)->getContent(), $front));
        $this->assertStringNotContainsString('Story false-claim', $front[0]);
        $this->assertStringContainsString('Story corrected', $front[0]);
        // The retracted story stays public, with its notice.
        $this->get($false->url())->assertOk()->assertSee('Retracted');
    }

    public function test_most_read_is_left_out_with_too_few_stories_and_escapes_headlines(): void
    {
        $story = $this->read('being-read', 9);
        $this->read('one', 8, 0, ['category_id' => $this->category('culture')->id]);
        $this->read('two', 7, 0, ['category_id' => $this->category('economy')->id]);
        $this->assertStringNotContainsString('Most read', $this->get($story->url())->assertOk()->getContent());

        $this->read('three', 6, 0, ['category_id' => $this->category('science')->id, 'title' => 'Senate <script>alert(1)</script>']);
        $html = $this->get($story->url())->assertOk()->getContent();
        $this->assertSame(['Story one', 'Story two', 'Senate &lt;script&gt;alert(1)&lt;/script&gt;'], $this->mostRead($html));
    }

    public function test_a_story_offers_googles_favorites_address_for_the_configured_site(): void
    {
        config(['app.url' => 'https://thenaijamirror.com']);
        $story = $this->published($this->author);
        $html = $this->get('/news/'.$story->slug)->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'href="https://www.google.com/preferences/favorites?q=thenaijamirror.com" target="_blank" rel="noopener noreferrer"'));
        $this->assertStringContainsString('>Add to favorites on Google</a>', $html);
        $this->assertStringNotContainsString('news.google.com', $html, 'no Google script: nothing is loaded from Google');
        $this->get('/')->assertOk()->assertDontSee('google.com/preferences', false);
    }

    public function test_previews_have_neither_block(): void
    {
        foreach (range(1, 4) as $i) {
            $this->read('top-'.$i, 10 + $i);
        }
        $draft = $this->article($this->author);
        $url = URL::temporarySignedRoute('preview.shared', now()->addHour(), ['article' => $draft->id, 'rev' => $draft->revision]);
        $this->get($url)->assertOk()->assertSee('Confidential preview')
            ->assertDontSee('google.com/preferences', false)->assertDontSee('class="most-read"', false);
    }
}
