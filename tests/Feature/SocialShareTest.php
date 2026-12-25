<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Media;
use App\Models\Tag;
use App\Models\User;
use App\Support\ArticleSlug;
use App\Support\ShareCard;
use App\Support\ShareImage;
use App\Support\ShortLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Owner, 2026-12-12: "make sure that if our news platform links is been shared in any social media it should
 * display our site and try to reduce the length of the URL". Link-preview tags on every public page type,
 * short /s/ share links and share buttons. Slug rules (canonical addresses) are deliberately left unchanged.
 */
class SocialShareTest extends TestCase
{
    use RefreshDatabase;

    /** @param list<array{0:int,1:int}> $sizes */
    private function media(User $user, array $sizes, string $alt = 'Senate chamber in Abuja'): Media
    {
        $uuid = (string) Str::uuid();

        return Media::create([
            'uuid' => $uuid, 'status' => 'approved', 'original_name' => 'a.jpg', 'mime' => 'image/jpeg', 'size' => 1,
            'width' => end($sizes)[0], 'height' => end($sizes)[1], 'sha256' => hash('sha256', $uuid), 'alt' => $alt, 'credit' => 'Staff',
            'license' => 'Own', 'scan_status' => 'clean', 'uploaded_by' => $user->id,
            'variants' => array_merge(
                array_map(fn ($s) => ['format' => 'webp', 'width' => $s[0], 'height' => $s[1], 'path' => "media/{$uuid}/{$s[0]}.webp"], $sizes),
                array_map(fn ($s) => ['format' => 'jpeg', 'width' => $s[0], 'height' => $s[1], 'path' => "media/{$uuid}/{$s[0]}.jpg"], $sizes),
            ),
        ]);
    }

    /** All <meta property|name="..." content="..."> pairs of a page, keyed by property (repeated ones as lists). */
    private function meta(string $html): array
    {
        preg_match_all('~<meta (?:property|name)="([^"]+)" content="([^"]*)">~', $html, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as [, $key, $value]) {
            $out[$key][] = $value;
        }

        return $out;
    }

    private function one(array $meta, string $key): ?string
    {
        $this->assertLessThanOrEqual(1, count($meta[$key] ?? []), "$key appears once at most");

        return $meta[$key][0] ?? null;
    }

    private function canonical(string $html): string
    {
        $this->assertSame(1, preg_match('~<link rel="canonical" href="([^"]+)">~', $html, $m));

        return $m[1];
    }

    public function test_story_with_a_photo_shares_the_1200_derivative_with_its_size_type_and_alt(): void
    {
        $owner = $this->staff();
        $media = $this->media($owner, [[480, 270], [800, 450], [1200, 675], [1600, 900]]);
        $story = $this->published($owner, null, ['slug' => 'senate-passes-budget', 'title' => 'Senate passes budget', 'lead_media_id' => $media->id]);
        $story->tags()->attach(Tag::query()->create(['name' => 'Budget', 'slug' => 'budget']));

        $html = $this->get('/news/senate-passes-budget')->assertOk()->getContent();
        $meta = $this->meta($html);
        $image = Storage::disk('public')->url("media/{$media->uuid}/1200.jpg");

        $this->assertSame($story->url(), $this->canonical($html), 'canonical address unchanged');
        $this->assertSame($story->url(), $this->one($meta, 'og:url'));
        $this->assertSame('article', $this->one($meta, 'og:type'));
        $this->assertSame('Senate passes budget | '.config('app.name'), $this->one($meta, 'og:title'));
        $this->assertSame($image, $this->one($meta, 'og:image'));
        $this->assertSame('image/jpeg', $this->one($meta, 'og:image:type'));
        $this->assertSame('1200', $this->one($meta, 'og:image:width'));
        $this->assertSame('675', $this->one($meta, 'og:image:height'));
        $this->assertSame('Senate chamber in Abuja', $this->one($meta, 'og:image:alt'));
        $this->assertSame($image, $this->one($meta, 'twitter:image'));
        $this->assertSame('Senate chamber in Abuja', $this->one($meta, 'twitter:image:alt'));
        $this->assertSame('summary_large_image', $this->one($meta, 'twitter:card'));
        $this->assertSame('Senate passes budget | '.config('app.name'), $this->one($meta, 'twitter:title'));
        $this->assertSame('Summary', $this->one($meta, 'twitter:description'));
        $this->assertSame(config('app.name'), $this->one($meta, 'og:site_name'));
        $this->assertSame($owner->publicUrl(), $this->one($meta, 'article:author'));
        $this->assertSame(['Budget'], $meta['article:tag']);
        $this->assertNotNull($this->one($meta, 'article:published_time'));
        $this->assertSame('Politics', $this->one($meta, 'article:section'));
        $this->assertArrayNotHasKey('twitter:site', $meta, 'no X account is configured');
    }

    public function test_a_picture_too_heavy_for_a_chat_app_gives_way_to_its_smaller_copy(): void
    {
        // WhatsApp is widely reported to leave out a preview picture above about 300 KB (its own guide says 600 KB).
        Storage::fake('public');
        $owner = $this->staff();
        $media = $this->media($owner, [[480, 270], [800, 450], [1200, 675]]);
        foreach ([480 => 50_000, 800 => 200_000, 1200 => 340_000] as $width => $bytes) {
            Storage::disk('public')->put("media/{$media->uuid}/{$width}.jpg", str_repeat('x', $bytes));
        }
        $this->published($owner, null, ['slug' => 'heavy', 'lead_media_id' => $media->id]);
        $meta = $this->meta($this->get('/news/heavy')->assertOk()->getContent());
        $this->assertSame(Storage::disk('public')->url("media/{$media->uuid}/800.jpg"), $this->one($meta, 'og:image'));
        $this->assertSame(['800', '450'], [$this->one($meta, 'og:image:width'), $this->one($meta, 'og:image:height')]);

        // Light enough: the large one, as before.
        Storage::disk('public')->put("media/{$media->uuid}/1200.jpg", str_repeat('x', 250_000));
        app(\App\Services\ContentCache::class)->bump();
        $this->assertSame(Storage::disk('public')->url("media/{$media->uuid}/1200.jpg"), ShareImage::forArticle(Article::query()->where('slug', 'heavy')->firstOrFail())->url);
    }

    public function test_a_narrow_photo_uses_its_largest_derivative_with_the_real_size(): void
    {
        $owner = $this->staff();
        $media = $this->media($owner, [[480, 490], [800, 816]], '');
        $this->published($owner, null, ['slug' => 'narrow-photo', 'title' => 'Narrow photo story', 'lead_media_id' => $media->id]);

        $meta = $this->meta($this->get('/news/narrow-photo')->getContent());
        $this->assertSame(Storage::disk('public')->url("media/{$media->uuid}/800.jpg"), $this->one($meta, 'og:image'));
        $this->assertSame(['800', '816'], [$this->one($meta, 'og:image:width'), $this->one($meta, 'og:image:height')]);
        $this->assertSame('Narrow photo story', $this->one($meta, 'og:image:alt'), 'the headline describes a photo without alt text');
    }

    public function test_story_without_a_photo_or_with_only_a_drawing_shares_its_headline_card(): void
    {
        $owner = $this->staff();
        $stories = [
            $this->published($owner, null, ['slug' => 'no-photo', 'title' => 'Budget & "roads"']),
            $this->published($owner, null, ['slug' => 'drawing-only', 'title' => 'City plan', 'illustration' => 'city']),
        ];
        $this->assertStringEndsWith('assets/city.svg', (string) Article::query()->where('slug', 'drawing-only')->first()?->imageUrl());

        foreach ($stories as $story) {
            $path = '/news/'.$story->slug;
            $card = url('/share-cards/'.ShortLink::code($story->id).'-'.ShareCard::version($story).'.jpg');
            $html = $this->get($path)->assertOk()->getContent();
            $meta = $this->meta($html);
            $this->assertSame($card, $this->one($meta, 'og:image'), $path);
            $this->assertSame(['1200', '630', 'image/jpeg'], [$this->one($meta, 'og:image:width'), $this->one($meta, 'og:image:height'), $this->one($meta, 'og:image:type')]);
            $this->assertSame(e(config('app.name').' text card (no photograph): '.$story->title), $this->one($meta, 'og:image:alt'));
            $this->assertSame($card, $this->one($meta, 'twitter:image'));
            $this->assertStringNotContainsString('.svg"', implode(' ', array_merge(...array_values($meta))), 'no SVG in link previews');
        }
    }

    public function test_share_picture_is_the_story_own_image_never_a_section_card(): void
    {
        // Branch feature/newsroom-covers adds Article::ownImageUrl() and makes imageUrl() fall back to an SVG section
        // card (/cards/<section>.svg); social metadata must use only ownImageUrl(). These stand-ins behave like that.
        $noPhoto = new class extends Article
        {
            public function ownImageUrl(int $width = 1200): ?string
            {
                return null;
            }

            public function imageUrl(int $width = 1200): ?string
            {
                return url('/cards/politics.svg');
            }
        };
        $noPhoto->forceFill(['title' => 'No photo story']);
        $this->assertEquals(ShareImage::default(), ShareImage::forArticle($noPhoto), 'a story without its own picture shares the site card');

        $rasterCard = new class extends Article
        {
            public function ownImageUrl(int $width = 1200): ?string
            {
                return null;
            }

            public function imageUrl(int $width = 1200): ?string
            {
                return asset('brand/social-banner.jpg');
            }
        };
        $rasterCard->forceFill(['title' => 'Card story']);
        $this->assertEquals(ShareImage::default(), ShareImage::forArticle($rasterCard), 'even a raster section card is never offered as the story picture');

        $ownRaster = new class extends Article
        {
            public function ownImageUrl(int $width = 1200): ?string
            {
                return asset('brand/social-banner.jpg');
            }
        };
        $ownRaster->forceFill(['title' => 'Own picture story']);
        $image = ShareImage::forArticle($ownRaster);
        [$w, $h] = getimagesize(public_path('brand/social-banner.jpg'));
        $this->assertSame(asset('brand/social-banner.jpg'), $image->url);
        $this->assertSame([$w, $h, 'image/jpeg', 'Own picture story'], [$image->width, $image->height, $image->type, $image->alt], 'a raster file in public/ gets its real size');

        $this->assertNull(ShareImage::rasterType('https://example.test/a.svg'));
        $this->assertNull(ShareImage::rasterType('https://example.test/noextension'));
        $this->assertSame('image/png', ShareImage::rasterType('https://example.test/a.PNG?v=2'));
    }

    public function test_titles_descriptions_and_alt_text_are_escaped(): void
    {
        $owner = $this->staff();
        $media = $this->media($owner, [[1200, 630]], 'Crowd "outside" <the> court & more');
        $this->published($owner, null, ['slug' => 'escaped-story', 'title' => 'Tinubu says "no" to <b>bold</b> & co', 'excerpt' => 'It\'s "quoted" <i>here</i>', 'lead_media_id' => $media->id]);

        $html = $this->get('/news/escaped-story')->assertOk()->getContent();
        $this->assertStringNotContainsString('<b>bold</b>', $html);
        $this->assertStringNotContainsString('<i>here</i>', $html);
        $this->assertStringContainsString('property="og:title" content="Tinubu says &quot;no&quot; to &lt;b&gt;bold&lt;/b&gt; &amp; co | ', $html);
        $this->assertStringContainsString('name="twitter:title" content="Tinubu says &quot;no&quot; to &lt;b&gt;bold&lt;/b&gt; &amp; co | ', $html);
        $this->assertStringContainsString('name="twitter:description" content="It&#039;s &quot;quoted&quot; &lt;i&gt;here&lt;/i&gt;"', $html);
        $this->assertStringContainsString('property="og:image:alt" content="Crowd &quot;outside&quot; &lt;the&gt; court &amp; more"', $html);
        $this->assertStringContainsString('data-share-title="Tinubu says &quot;no&quot; to &lt;b&gt;bold&lt;/b&gt; &amp; co"', $html);
    }

    public function test_every_other_public_page_type_gets_branded_preview_tags(): void
    {
        $author = $this->staff();
        $this->published($author, null, ['slug' => 'politics-story']);
        $this->published($author, $this->category('business'), ['slug' => 'business-story']);
        $this->assertNotEmpty($author->fresh()->slug);

        foreach (['/', '/sections/business', '/politics', '/autonomist-movements', $author->fresh()->publicUrl(), '/about', '/podcast', '/corrections', '/contact'] as $path) {
            $response = $this->get($path);
            $this->assertSame(200, $response->status(), $path);
            $html = $response->getContent();
            $meta = $this->meta($html);
            $this->assertSame(config('app.name'), $this->one($meta, 'og:site_name'), $path);
            $this->assertSame($this->canonical($html), $this->one($meta, 'og:url'), "$path: og:url equals canonical");
            $this->assertNotSame('', (string) $this->one($meta, 'og:title'), $path);
            $this->assertNotSame('', (string) $this->one($meta, 'og:description'), $path);
            $this->assertSame(asset('brand/og-default.jpg'), $this->one($meta, 'og:image'), $path);
            $this->assertSame(['1200', '630'], [$this->one($meta, 'og:image:width'), $this->one($meta, 'og:image:height')], $path);
            $this->assertSame('image/jpeg', $this->one($meta, 'og:image:type'), $path);
            $this->assertSame(asset('brand/og-default.jpg'), $this->one($meta, 'twitter:image'), $path);
            $this->assertSame($this->one($meta, 'og:title'), $this->one($meta, 'twitter:title'), $path);
            $this->assertSame('summary_large_image', $this->one($meta, 'twitter:card'), $path);
        }
        $this->assertSame('profile', $this->one($this->meta($this->get($author->fresh()->publicUrl())->getContent()), 'og:type'));
        $this->assertSame('website', $this->one($this->meta($this->get('/')->getContent()), 'og:type'));
        $this->assertSame(config('site.description'), $this->one($this->meta($this->get('/')->getContent()), 'og:description'));
    }

    public function test_x_account_is_announced_only_when_a_valid_handle_is_configured(): void
    {
        config(['site.twitter_handle' => '@NaijaMirror_1']);
        $this->assertSame('@NaijaMirror_1', $this->one($this->meta($this->get('/about')->getContent()), 'twitter:site'));

        config(['site.twitter_handle' => 'bad"handle<script>']);
        $this->assertArrayNotHasKey('twitter:site', $this->meta($this->get('/about')->getContent()));
    }

    public function test_short_link_forwards_a_published_story_to_its_canonical_address(): void
    {
        config(['site.indexable' => true]);
        $story = $this->published($this->staff(), null, ['slug' => 'budget-passes']);
        $code = ShortLink::code($story->id);

        $this->assertSame($story->id, ShortLink::id($code));
        $this->assertSame(url('/s/'.$code), ShortLink::url($story));
        $response = $this->get('/s/'.$code)->assertStatus(301)->assertRedirect($story->url());
        $this->assertSame('noindex', $response->headers->get('X-Robots-Tag'));
        $this->assertStringContainsString('public', (string) $response->headers->get('Cache-Control'));
        $this->assertSame([], $response->headers->getCookies(), 'no session cookie, so the forward can be cached');

        // The query string is not carried over, and nothing in it can steer the destination.
        $this->get('/s/'.$code.'?to=https://evil.example')->assertStatus(301)->assertRedirect($story->url());
    }

    public function test_a_chat_app_gets_the_preview_from_the_short_link_itself(): void
    {
        config(['site.indexable' => true]);
        $owner = $this->staff();
        $media = $this->media($owner, [[480, 270], [1200, 675]]);
        $story = $this->published($owner, null, ['slug' => 'budget-passes', 'title' => 'Budget "passes"', 'excerpt' => 'What the <vote> means', 'lead_media_id' => $media->id]);
        $path = '/s/'.ShortLink::code($story->id);
        $page = $this->meta($this->get('/news/budget-passes')->getContent());

        foreach (['WhatsApp/2.2587.9 W', 'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)', 'TelegramBot (like TwitterBot)', 'LinkedInBot/1.0', 'Slackbot-LinkExpanding 1.0'] as $agent) {
            $response = $this->withHeader('User-Agent', $agent)->get($path)->assertOk();
            $html = $response->getContent();
            $meta = $this->meta($html);
            foreach (['og:title', 'og:description', 'og:url', 'og:type', 'og:image', 'og:image:width', 'og:image:type', 'twitter:card'] as $key) {
                $this->assertSame($page[$key], $meta[$key], $key.' as on the story page');
            }
            $this->assertSame($story->url(), $this->canonical($html));
            $this->assertStringContainsString('<a href="'.$story->url().'">', $html, 'a person who gets here can go on');
            $this->assertStringNotContainsString('<vote>', $html);
            $this->assertSame('noindex', $response->headers->get('X-Robots-Tag'));
            $this->assertStringContainsString('User-Agent', (string) $response->headers->get('Vary'));
            $this->assertSame([], $response->headers->getCookies());
        }
        // Readers (also in a chat app's own browser) and search engines are forwarded as before.
        foreach (['Mozilla/5.0 (Windows NT 10.0) Chrome/159.0.0.0', 'Googlebot/2.1', 'Mozilla/5.0 (Linux; Android 14) Chrome/159.0 Mobile Safari/537.36 Viber/24.1',
            'Mozilla/5.0 (iPhone; CPU iPhone OS 19_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148 WhatsApp/2.25'] as $agent) {
            $response = $this->withHeader('User-Agent', $agent)->get($path)->assertStatus(301)->assertRedirect($story->url());
            $this->assertStringContainsString('User-Agent', (string) $response->headers->get('Vary'));
        }
        // Nothing of an unpublished story, whoever asks.
        $draft = $this->article($owner, null, ['slug' => 'a-draft']);
        $this->published($owner, null, ['slug' => 'newer']);
        app(\App\Services\ContentCache::class)->bump();
        $this->withHeader('User-Agent', 'WhatsApp/2.2587.9 W')->get('/s/'.ShortLink::code($draft->id))->assertNotFound();
    }

    public function test_the_shared_message_is_short_and_safe_for_a_chat(): void
    {
        $story = $this->published($this->staff(), null, ['slug' => 'long', 'title' => 'A *starred* headline', 'excerpt' => "First line.\n".str_repeat('A long summary that goes on. ', 20)]);
        $message = ShortLink::message($story);
        $this->assertStringStartsWith("*A starred headline*\n\nFirst line. A long summary", $message);
        $this->assertStringEndsWith("\n\nRead more: ".ShortLink::url($story), $message);
        $this->assertLessThan(420, mb_strlen($message));
        $story->update(['excerpt' => '']);
        $this->assertSame("*A starred headline*\n\nRead more: ".ShortLink::url($story), ShortLink::message($story));
    }

    public function test_a_request_with_another_port_never_changes_the_preview_others_get(): void
    {
        config(['app.url' => 'https://thenaijamirror.com']);
        $path = '/s/'.ShortLink::code($this->published($this->staff(), null, ['slug' => 'budget-passes'])->id);
        $this->withHeader('User-Agent', 'WhatsApp/2.2587.9 W')->get('https://thenaijamirror.com:8443'.$path)->assertOk();
        $html = (string) $this->withHeader('User-Agent', 'WhatsApp/2.2587.9 W')->get('https://thenaijamirror.com'.$path)->assertOk()->getContent();
        $this->assertStringNotContainsString(':8443', $html);
        $this->assertStringContainsString('content="https://thenaijamirror.com/news/budget-passes"', $html);
    }

    public function test_a_retracted_story_is_shared_as_retracted_and_without_its_claims(): void
    {
        $story = $this->published($this->staff(), null, ['slug' => 'withdrawn', 'title' => 'A claim', 'excerpt' => 'Details of the claim']);
        $story->corrections()->create(['type' => 'retraction', 'note' => 'We withdrew this story.', 'published_at' => now(), 'user_id' => $story->user_id]);
        $story = $story->fresh();
        $this->assertSame("*Retracted: A claim*\n\nRead more: ".ShortLink::url($story), ShortLink::message($story));
        $html = (string) $this->get('/news/withdrawn')->assertOk()->getContent();
        $this->assertStringContainsString('data-share-title="Retracted: A claim" data-share-text=""', $html);
        $this->assertStringContainsString('&amp;text='.rawurlencode('Retracted: A claim').'"', $html);
        $preview = $this->meta((string) $this->withHeader('User-Agent', 'WhatsApp/2.2587.9 W')->get('/s/'.ShortLink::code($story->id))->assertOk()->getContent());
        $this->assertStringStartsWith('Retracted: A claim', (string) $this->one($preview, 'og:title'));
        $this->assertStringNotContainsString('Details', (string) $this->one($preview, 'og:description'));
    }

    public function test_short_link_is_404_for_unknown_unpublished_scheduled_and_embargoed_stories(): void
    {
        $author = $this->staff();
        $draft = $this->article($author, null, ['slug' => 'a-draft']);
        $scheduled = $this->article($author, null, ['slug' => 'later', 'status' => 'scheduled', 'publish_at' => now()->addDay()]);
        $embargoed = $this->published($author, null, ['slug' => 'embargoed', 'embargo_until' => now()->addHour()]);
        $archived = $this->article($author, null, ['slug' => 'gone', 'status' => 'archived']);
        $visible = $this->published($author, null, ['slug' => 'visible']);

        foreach ([$draft, $scheduled, $embargoed, $archived] as $story) {
            $this->get('/s/'.ShortLink::code($story->id))->assertNotFound();
        }
        $code = ShortLink::code($visible->id);
        foreach (['0', '0'.$code, strtoupper('z'.$code), 'zzzzzzzz', 'zzzzzzzzz', 'evil.example', '-1'] as $bad) {
            $this->get('/s/'.$bad)->assertNotFound();
        }
        $this->assertNull(ShortLink::id('0'.$code));
        $this->assertNull(ShortLink::id(''));
        $this->assertSame($draft->url(), ShortLink::forSharing($draft), 'unpublished stories are never given a short link');
    }

    public function test_made_up_short_codes_write_nothing_to_the_cache(): void
    {
        $story = $this->published($this->staff(), null, ['slug' => 'budget-passes']);
        $version = app(\App\Services\ContentCache::class)->version();
        $key = fn (int $id) => 'public:'.$version.':short-link:'.$id;

        $this->get('/s/'.ShortLink::code($story->id))->assertStatus(301);
        $this->assertTrue(\Illuminate\Support\Facades\Cache::has($key($story->id)), 'a real story is cached');

        // Codes above the highest visible story number are refused before any per-code cache entry is written.
        foreach ([$story->id + 1, $story->id + 500, 2_000_000_000] as $id) {
            $this->get('/s/'.ShortLink::code($id))->assertNotFound();
            $this->assertFalse(\Illuminate\Support\Facades\Cache::has($key($id)), "no cache entry for made-up code of $id");
        }

        // A story published later is reachable once the content-cache version moves on, which every publish does
        // (ArticleWorkflow and the scheduled articles:publish-due both bump it).
        $later = $this->published($this->staff(), null, ['slug' => 'later-story']);
        app(\App\Services\ContentCache::class)->bump();
        $this->get('/s/'.ShortLink::code($later->id))->assertStatus(301)->assertRedirect($later->url());
    }

    public function test_short_links_are_rate_limited_per_reader_address(): void
    {
        $route = app('router')->getRoutes()->getByName('short');
        $this->assertContains('throttle:short-links', $route->gatherMiddleware());

        $limit = \Illuminate\Support\Facades\RateLimiter::limiter('short-links')(request());
        $this->assertSame(300, $limit->maxAttempts, 'generous, because many mobile readers share one carrier address');
        $this->assertSame(60, $limit->decaySeconds);

        // The wiring: with a tiny allowance the next request from the same address is refused.
        \Illuminate\Support\Facades\RateLimiter::for('short-links', fn ($r) => \Illuminate\Cache\RateLimiting\Limit::perMinute(2)->by('short:'.$r->ip()));
        $code = ShortLink::code($this->published($this->staff(), null, ['slug' => 'budget-passes'])->id);
        $this->get('/s/'.$code)->assertStatus(301);
        $this->get('/s/zzz')->assertNotFound();
        $this->get('/s/'.$code)->assertStatus(429);
    }

    public function test_short_links_stay_out_of_sitemaps_and_robots_rules(): void
    {
        config(['site.indexable' => true]);
        $this->published($this->staff(), null, ['slug' => 'budget-passes']);

        $this->assertDoesNotMatchRegularExpression('~^Disallow: /s(/|$)~m', $this->get('/robots.txt')->getContent());
        $this->assertStringNotContainsString('/s/', $this->get('/news-sitemap.xml')->getContent());
        $index = $this->get('/sitemap.xml')->getContent();
        preg_match_all('~<loc>([^<]+)</loc>~', $index, $shards);
        $this->assertNotEmpty($shards[1]);
        foreach ($shards[1] as $shard) {
            $this->assertStringNotContainsString('/s/', $this->get($shard)->getContent());
        }
    }

    public function test_share_buttons_use_the_short_link_and_need_no_third_party_script(): void
    {
        $story = $this->published($this->staff(), null, ['slug' => 'budget-and-you', 'title' => 'Budget & you']);
        $short = ShortLink::url($story);
        $s = rawurlencode($short);
        $c = rawurlencode($story->url());
        $t = rawurlencode('Budget & you');

        $html = $this->get('/news/budget-and-you')->assertOk()->getContent();
        $this->assertStringContainsString('aria-label="Share this story"', $html);
        // Owner, 2026-12-25: a chat must show what the story says even when WhatsApp makes no picture card.
        $message = "*Budget & you*\n\nSummary\n\nRead more: ".$short;
        $this->assertStringContainsString('href="https://wa.me/?text='.rawurlencode($message).'"', $html);
        $this->assertStringContainsString('data-copy-link="'.e($message).'" data-copied="Copied. Paste it into your chat and wait for the picture before you send."', $html);
        $this->assertStringContainsString('data-share-text="Summary"', $html);
        $this->assertStringContainsString('href="https://x.com/intent/post?url='.$s.'&amp;text='.$t.'"', $html);
        $this->assertStringContainsString('href="https://t.me/share/url?url='.$s.'&amp;text='.$t.'"', $html);
        $this->assertStringContainsString('href="mailto:?subject='.$t.'&amp;body='.$t.'%0A%0A'.$s.'"', $html);
        $this->assertStringContainsString('href="https://www.facebook.com/sharer/sharer.php?u='.$c.'"', $html);
        $this->assertStringContainsString('href="https://www.linkedin.com/sharing/share-offsite/?url='.$c.'"', $html);
        $this->assertStringContainsString('data-share-url="'.$short.'" hidden>', $html);
        $this->assertStringContainsString('<button type="button" data-copy-link="'.$short.'" hidden>Copy short link</button>', $html);
        $this->assertStringContainsString('Short link: <code>'.ShortLink::display($short).'</code>', $html);
        foreach (['WhatsApp', 'Facebook', 'X', 'LinkedIn', 'Telegram'] as $network) {
            $this->assertStringContainsString('aria-label="Share on '.$network.' (opens in a new tab)"', $html);
        }
        $this->assertSame($story->url(), $this->canonical($html), 'the short link never becomes canonical');
        preg_match_all('~<script[^>]+src="([^"]+)"~', $html, $scripts);
        foreach ($scripts[1] as $src) {
            $this->assertStringStartsWith(url('/'), $src, 'only first-party scripts load');
        }
    }

    public function test_slug_rules_are_unchanged_so_the_2026_12_05_migration_stays_reproducible(): void
    {
        // The slug rules decide every story's canonical /news/ address and are replayed by the 2026-12-05 migration
        // (shortenExistingSlugs). Changing them needs the owner's approval, so this branch leaves them as they were:
        // no word limit, at most 60 characters for an automatic slug, typed slugs cut at 80 characters.
        $this->assertSame('one-two-three-four-five-six-seven-eight-nine-ten', ArticleSlug::fromTitle('One two three four five six seven eight nine ten'));
        $this->assertLessThanOrEqual(ArticleSlug::AUTO_LENGTH, strlen(ArticleSlug::fromTitle(str_repeat('Extraordinarily ', 12))));
        $this->assertFalse(defined(ArticleSlug::class.'::AUTO_WORDS'));

        $long = 'india-and-bangladesh-trade-claims-over-suspected-drones-as-ganges-water-treaty-expires-soon';
        $this->assertSame('india-and-bangladesh-trade-claims-over-suspected-drones-as-ganges-water-treaty-e', ArticleSlug::normalise($long));
        $this->assertSame(substr(str_repeat('a', 90), 0, 80), ArticleSlug::normalise(str_repeat('a', 90)));
    }

    public function test_resaving_an_old_long_slug_story_keeps_its_address(): void
    {
        $owner = $this->staff(\App\Enums\Role::Owner);
        $slug = 'who-asks-un-security-council-for-six-month-truce-in-eastern-congo-to-contain-ebo';
        $story = $this->published($owner, null, ['slug' => $slug, 'title' => 'WHO asks UN Security Council for six-month truce in eastern Congo to contain Ebola']);

        $this->signIn($owner)->put("/admin/articles/{$story->id}", [
            'category_id' => $story->category_id, 'title' => $story->title, 'excerpt' => 'Summary', 'body' => 'Body text',
            'body_format' => 'markdown', 'kind' => 'news', 'status' => 'published', 'slug' => $slug, 'version' => $story->revision,
        ])->assertSessionHasNoErrors();
        $this->assertSame($slug, $story->fresh()->slug);

        $this->signIn($owner)->put("/admin/articles/{$story->id}", [
            'category_id' => $story->category_id, 'title' => 'A new headline for the same story entirely', 'excerpt' => 'Summary', 'body' => 'Body text',
            'body_format' => 'markdown', 'kind' => 'news', 'status' => 'published', 'version' => $story->fresh()->revision,
        ])->assertSessionHasNoErrors();
        $this->assertSame($slug, $story->fresh()->slug, 'a new headline does not change an existing address');
    }
}
