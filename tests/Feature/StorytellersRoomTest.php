<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Media;
use App\Models\Setting;
use App\Models\Storyteller;
use App\Models\StorytellerStory;
use App\Services\ContentCache;
use App\Services\Seo\SitemapService;
use App\Support\StoryRoom;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** The Storytellers room as readers see it: /storytellers, a person, a story, and where it does not appear. */
class StorytellersRoomTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['site.indexable' => true]);
    }

    private function person(string $name = 'Example Person', array $with = []): Storyteller
    {
        return Storyteller::query()->create($with + ['name' => $name, 'slug' => Storyteller::freeSlug($name), 'place' => 'Example Town'])->fresh();
    }

    private function story(Storyteller $person, string $title, array $with = []): StorytellerStory
    {
        $story = new StorytellerStory(['storyteller_id' => $person->id, 'title' => $title, 'kind' => 'memory', 'status' => 'published',
            'body' => "Example first paragraph.\n\nExample second paragraph."]);
        $story->forceFill($with + ['published_at' => now()->subHour()]);
        $story->slug ??= $story->freeSlug();
        $story->save();
        app(ContentCache::class)->bump();

        return $story;
    }

    private function picture(): Media
    {
        Storage::fake('public');
        Storage::disk('public')->put('media/example/800.jpg', 'x');

        return Media::query()->create(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'status' => 'approved', 'original_name' => 'example', 'mime' => 'image/jpeg', 'size' => 1,
            'width' => 800, 'height' => 500, 'sha256' => str_repeat('a', 64), 'alt' => 'Example', 'uploaded_by' => $this->staff(Role::Owner)->id,
            'variants' => [['format' => 'jpeg', 'width' => 800, 'height' => 500, 'path' => 'media/example/800.jpg']]]);
    }

    private function sitemap(): string
    {
        return (string) json_encode(iterator_to_array((new \ReflectionMethod(SitemapService::class, 'pages'))->invoke(app(SitemapService::class)), false), JSON_UNESCAPED_SLASHES);
    }

    public function test_an_empty_room_has_no_link_but_its_form_can_be_reached(): void
    {
        $this->get('/')->assertOk()->assertDontSee('/storytellers', false);
        $this->get('/storytellers')->assertOk()->assertSee('The first story will appear here')->assertSee('href="'.route('storytellers.tell').'"', false)
            ->assertSee('content="noindex,follow"', false);
        $this->assertStringNotContainsString('/storytellers', $this->sitemap());
    }

    public function test_the_newest_story_leads_and_only_published_ones_of_shown_people_appear(): void
    {
        $person = $this->person();
        $this->story($person, 'Example old story', ['published_at' => now()->subDays(3)]);
        $this->story($person, 'Example new story');
        $this->story($person, 'Example draft', ['status' => 'draft']);
        $this->story($person, 'Example waiting', ['status' => 'waiting']);
        $this->story($person, 'Example refused', ['status' => 'refused']);
        $this->story($person, 'Example later', ['published_at' => now()->addDay()]);
        $this->story($this->person('Example Hidden', ['status' => 'hidden']), 'Example of a hidden person');

        $page = $this->get('/storytellers')->assertOk()->assertSeeInOrder(['Example new story', 'Example old story', 'The storytellers', 'Example Person'])
            ->assertSee('content="index,follow', false);
        foreach (['Example draft', 'Example waiting', 'Example refused', 'Example later', 'Example of a hidden person', 'Example Hidden'] as $hidden) {
            $page->assertDontSee($hidden);
        }
        $this->get('/storytellers?page=2')->assertNotFound();
        foreach (['example-draft', 'example-waiting', 'example-refused', 'example-later', 'nothing-here'] as $slug) {
            $this->get('/storytellers/example-person/'.$slug)->assertNotFound();
        }
        $this->get('/storytellers/example-hidden')->assertNotFound();
        $this->get('/storytellers/example-hidden/example-hidden-person')->assertNotFound();
        $this->get('/storytellers/nobody')->assertNotFound();
        $this->get('/storytellers/example-person')->assertOk()->assertSee('Example new story')->assertSee('Example old story')->assertDontSee('Example draft');
    }

    public function test_a_story_says_it_is_personal_and_carries_everything_a_story_page_needs(): void
    {
        $person = $this->person();
        $this->story($person, 'Example other story', ['published_at' => now()->subDay()]);
        $story = $this->story($person, 'Example story', ['youtube_id' => 'aqz-KE-bpKQ', 'summary' => 'Example summary.']);

        $page = $this->get($story->url())->assertOk()
            ->assertSee('This is a personal story, not news reporting by The Naija Mirror.')
            ->assertSee('<p dir="auto">Example second paragraph.</p>', false)
            ->assertSee('data-article-body', false)->assertSee('data-listen-play', false)->assertSee('assets/listen.js', false)
            ->assertSee('data-youtube="aqz-KE-bpKQ"', false)->assertDontSee('<iframe', false)
            ->assertSee('<link rel="canonical" href="'.$story->url().'">', false)
            ->assertSee('Example other story')
            ->assertSee('https://wa.me/?text='.rawurlencode("*Example story*\n\nExample summary.\n\nRead more: ".$story->url()), false)
            ->assertSee('data-share-network="x"', false)->assertSee('data-copy-link', false)
            ->assertSee('"@type":"Article"', false)->assertSee('"@type":"Person"', false)->assertSee('"@type":"BreadcrumbList"', false)
            ->assertDontSee('NewsArticle', false)->assertDontSee('style="', false);
        $this->assertStringContainsString('/share-cards/storytellers/'.$story->id.'-', $page->getContent());

        Setting::put('features.listen', false);
        $this->get($story->url())->assertOk()->assertDontSee('data-listen-play', false);
        Setting::put('features.listen', true);
        // An English voice must not read Igbo.
        $story->update(['language' => 'ig']);
        $this->get($story->url())->assertOk()->assertSee('lang="ig"', false)->assertDontSee('data-listen-play', false);

        $this->get($person->url())->assertOk()->assertSee('"@type":"ProfilePage"', false)->assertSee('<link rel="canonical" href="'.$person->url().'">', false);
    }

    public function test_what_people_wrote_is_shown_as_plain_words(): void
    {
        $person = $this->person('Example <b>Person</b>', ['about' => 'Example <script>alert(1)</script>']);
        $story = $this->story($person, 'Example <img src=x onerror=alert(1)>', ['body' => "<script>alert(1)</script>\n\n[Example](https://example.test) https://example.test/bad"]);

        foreach (['/storytellers', $person->url(), $story->url(), '/'] as $address) {
            $page = $this->get($address)->assertOk()->assertDontSee('<script>alert', false)->assertDontSee('<img src=x', false)->assertDontSee('<b>Person', false);
            $this->assertDoesNotMatchRegularExpression('~href="https://example\.test~', (string) $page->getContent());
        }
    }

    public function test_it_is_never_news(): void
    {
        $this->published($this->staff(Role::Owner), null, ['title' => 'Real news headline']);
        $this->story($this->person(), 'Example moonlight story');

        foreach (['/latest', '/search?q=moonlight', '/feed.xml', '/news-sitemap.xml'] as $address) {
            $this->assertStringNotContainsString('Example moonlight story', (string) $this->get($address)->assertOk()->getContent(), $address);
        }
        $sitemap = $this->sitemap();
        foreach ([route('storytellers'), route('storytellers.person', 'example-person'), route('storytellers.story', ['example-person', 'example-moonlight-story'])] as $address) {
            $this->assertStringContainsString('"'.$address.'"', $sitemap);
        }
    }

    public function test_the_front_page_and_the_menu_show_the_newest_story_only_while_there_is_one(): void
    {
        $person = $this->person();
        $this->story($person, 'Example old story', ['published_at' => now()->subDay()]);
        $story = $this->story($person, 'Example new story');
        $this->get('/')->assertOk()->assertSee('Example new story')->assertDontSee('Example old story')->assertSee('<a href="'.route('storytellers').'"', false);

        Setting::put('features.storytellers', false);
        app(ContentCache::class)->bump();
        $this->get('/')->assertOk()->assertDontSee('/storytellers', false);
        foreach (['/storytellers', '/storytellers/tell-us-your-story', $person->url(), $story->url()] as $address) {
            $this->get($address)->assertNotFound();
        }
        $this->assertStringNotContainsString('/storytellers', $this->sitemap());
    }

    public function test_the_site_works_before_the_tables_exist(): void
    {
        Schema::drop('storyteller_stories');
        (new \ReflectionProperty(\App\Support\Tables::class, 'ready'))->setValue(null, []);
        $this->get('/')->assertOk()->assertDontSee('/storytellers', false);
        $this->get('/privacy')->assertOk();
        $this->get('/storytellers')->assertNotFound();
        $this->get('/storytellers/tell-us-your-story')->assertNotFound();
        $this->signIn($this->staff(Role::Owner))->get('/admin')->assertOk();
        $this->get('/admin/storytellers')->assertOk()->assertSee('not ready');
        $this->artisan('storytellers:prune')->assertSuccessful();
        $this->sitemap();
    }

    public function test_the_preview_card_exists_only_for_a_story_readers_can_see(): void
    {
        $story = $this->story($this->person(), 'Example story');
        $url = StoryRoom::shareImage($story->fresh())->url;
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get('/share-cards/storytellers/'.$story->id.'-000000000000.jpg')->assertRedirect($url);
        $story->update(['status' => 'draft']);
        $this->get($url)->assertNotFound();

        $story->update(['status' => 'published', 'title' => 'قصة']);
        $this->assertStringContainsString('og-default', StoryRoom::shareImage($story->fresh())->url);
        $story->forceFill(['picture_media_id' => $this->picture()->id, 'picture_alt' => 'An example picture'])->save();
        $this->get($story->fresh()->url())->assertOk()->assertSee('alt="An example picture"', false)
            ->assertSee('<meta property="og:image" content="'.url(Storage::disk('public')->url('media/example/800.jpg')).'">', false);
    }
}
