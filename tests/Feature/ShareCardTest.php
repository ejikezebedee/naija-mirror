<?php

namespace Tests\Feature;

use App\Http\Controllers\Public\ShareCardController;
use App\Models\Article;
use App\Models\Correction;
use App\Models\Media;
use App\Support\ShareCard;
use App\Support\ShareImage;
use App\Support\ShortLink;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The link-preview picture of a story without a photo: 166 of the 579 live stories had none on 2026-12-22 and all
 * showed the same logo card in WhatsApp, Facebook and X. The card is a link preview only, never the story's picture.
 */
class ShareCardTest extends TestCase
{
    use RefreshDatabase;

    /** The drawn cards of one test, kept away from those of a local site. */
    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();
        config(['site.indexable' => true]);
        $this->storage = sys_get_temp_dir().'/nm-share-cards-'.bin2hex(random_bytes(6));
        $this->app->useStoragePath($this->storage);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    private function story(array $attributes = []): Article
    {
        return $this->published($this->staff(), null, $attributes + ['title' => 'Senate passes budget']);
    }

    private function address(Article $article): string
    {
        return url('/share-cards/'.ShortLink::code($article->id).'-'.ShareCard::version($article).'.jpg');
    }

    /** @return list<string> */
    private function files(): array
    {
        return array_map('basename', File::glob(ShareCardController::folder().'/*'));
    }

    public function test_a_published_story_without_a_photo_gets_its_own_jpeg_card(): void
    {
        $story = $this->story();
        $this->assertSame($this->address($story), ShareImage::forArticle($story)->url);

        $response = $this->get($this->address($story))->assertOk();
        $size = getimagesizefromstring($response->getContent());
        $this->assertSame([1200, 630, 'image/jpeg'], [$size[0], $size[1], $size['mime']]);
        $this->assertSame('image/jpeg', $response->headers->get('Content-Type'));
        $this->assertSame('noindex', $response->headers->get('X-Robots-Tag'), 'stays out of image search');
        $this->assertTrue($response->headers->hasCacheControlDirective('public'));
        $this->assertSame([], $response->headers->getCookies(), 'no session cookie, so it can be cached');
        $this->assertNotSame(File::get(public_path(ShareImage::DEFAULT_PATH)), $response->getContent());
        $this->assertLessThan(300_000, strlen($response->getContent()), 'small enough for every chat app');

        // Drawn once: the second request is answered from the file.
        $this->assertSame([basename($this->address($story))], $this->files());
        File::put(ShareCardController::folder().'/'.basename($this->address($story)), 'kept');
        $this->assertSame('kept', $this->get($this->address($story))->getContent());
    }

    public function test_a_new_headline_gives_a_new_address_and_the_old_one_forwards(): void
    {
        $story = $this->story();
        $old = $this->address($story);
        $this->get($old)->assertOk();

        $story->update(['title' => 'Senate rejects budget']);
        $new = $this->address($story->fresh());
        $this->assertNotSame($old, $new);
        $this->get($old)->assertStatus(302)->assertRedirect($new);
        $this->get($new)->assertOk();
        $this->assertSame([basename($new)], $this->files(), 'the picture of the old headline is removed');

        $story->category->update(['name' => 'Government']);
        $this->assertNotSame($new, $this->address($story->fresh()), 'the section is on the card too');
    }

    public function test_two_first_requests_at_once_keep_the_card(): void
    {
        $story = $this->story();
        $name = basename($this->address($story));
        // Another request finishes the same card just before this one looks for earlier pictures.
        File::swap(new class($name) extends Filesystem
        {
            public function __construct(private readonly string $name) {}

            public function glob($pattern, $flags = 0): array
            {
                $this->put(dirname($pattern).'/'.$this->name, 'drawn by the other request');

                return parent::glob($pattern, $flags);
            }
        });
        $this->get($this->address($story))->assertOk();
        File::swap(new Filesystem);
        $this->assertSame([$name], $this->files());
    }

    public function test_made_up_addresses_draw_nothing(): void
    {
        $story = $this->story();
        $code = ShortLink::code($story->id);
        foreach (['000000000000', 'ffffffffffff'] as $version) {
            $this->get("/share-cards/{$code}-{$version}.jpg")->assertStatus(302)->assertRedirect($this->address($story));
        }
        $version = ShareCard::version($story);
        foreach (["zzzzzzzz-$version", "0$code-$version", "$code-short", $code, "$code-".strtoupper('abcdefabcdef')] as $name) {
            $this->get("/share-cards/$name.jpg")->assertNotFound();
        }
        $this->assertSame([], $this->files());
    }

    public function test_the_route_is_rate_limited(): void
    {
        $this->assertContains('throttle:120,1,share-card', app('router')->getRoutes()->getByName('share-card')->gatherMiddleware());
        $this->get($this->address($this->story()))->assertHeader('X-RateLimit-Limit', '120');
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function hidden(): array
    {
        return [
            'draft' => [['status' => 'draft']],
            'in review' => [['status' => 'review']],
            'scheduled' => [['status' => 'scheduled', 'publish_at' => '2037-01-01 00:00:00']],
            'embargoed' => [['embargo_until' => '2037-01-01 00:00:00']],
            'archived' => [['status' => 'archived']],
            'noindexed' => [['indexable' => false]],
        ];
    }

    /** @param  array<string, mixed>  $attributes */
    #[DataProvider('hidden')]
    public function test_a_story_that_is_not_public_has_no_card(array $attributes): void
    {
        $story = $this->story($attributes);
        $this->assertNull(ShareCard::url($story));
        $this->assertEquals(ShareImage::default(), ShareImage::forArticle($story));
        $this->get($this->address($story))->assertNotFound();
        $this->assertSame([], $this->files());
    }

    public function test_a_card_stops_when_the_story_is_withdrawn_or_retracted(): void
    {
        $withdrawn = $this->story();
        $this->get($this->address($withdrawn))->assertOk();
        $withdrawn->update(['status' => 'archived']);
        $this->get($this->address($withdrawn))->assertNotFound();

        $retracted = $this->story();
        $this->get($this->address($retracted))->assertOk();
        Correction::query()->create(['article_id' => $retracted->id, 'user_id' => $retracted->user_id, 'type' => 'retraction', 'note' => 'Withdrawn.', 'published_at' => now()]);
        $this->get($this->address($retracted))->assertRedirect(asset(ShareImage::DEFAULT_PATH));
        $this->get('/news/'.$retracted->slug)->assertOk()
            ->assertSee('<meta property="og:image" content="'.asset(ShareImage::DEFAULT_PATH).'">', false);
    }

    public function test_a_shared_preview_of_a_draft_shows_no_card(): void
    {
        $draft = $this->story(['status' => 'draft']);
        $this->get(\Illuminate\Support\Facades\URL::temporarySignedRoute('preview.shared', now()->addHour(), ['article' => $draft->id, 'rev' => $draft->revision]))
            ->assertOk()->assertDontSee('/share-cards/', false);
    }

    public function test_a_story_that_gains_a_photo_shares_the_photo(): void
    {
        $story = $this->story();
        $card = $this->address($story);
        $media = Media::create([
            'uuid' => 'aaaaaaaa-0000-4000-8000-000000000001', 'status' => 'approved', 'original_name' => 'a.jpg', 'mime' => 'image/jpeg', 'size' => 1,
            'width' => 1200, 'height' => 675, 'sha256' => hash('sha256', 'a'), 'alt' => 'Senate chamber', 'credit' => 'Staff',
            'license' => 'Own', 'scan_status' => 'clean', 'uploaded_by' => $story->user_id,
            'variants' => [['format' => 'jpeg', 'width' => 1200, 'height' => 675, 'path' => 'media/a/1200.jpg']],
        ]);
        $story->update(['lead_media_id' => $media->id]);

        $photo = ShareImage::forArticle($story->fresh());
        $this->assertStringEndsWith('media/a/1200.jpg', $photo->url);
        $this->assertSame('Senate chamber', $photo->alt);
        $this->get($card)->assertStatus(302)->assertRedirect($photo->url);
    }

    public function test_the_card_is_a_link_preview_only(): void
    {
        $story = $this->story();
        $html = $this->get('/news/'.$story->slug)->assertOk()->getContent();
        // og:image, og:image:secure_url (https only) and twitter:image; nowhere else on the page.
        preg_match_all('~<[^>]*/share-cards/[^>]*>~', $html, $tags);
        $this->assertNotEmpty($tags[0]);
        foreach ($tags[0] as $tag) {
            $this->assertMatchesRegularExpression('~^<meta (property="og:image(:secure_url)?"|name="twitter:image") ~', $tag);
        }
        $this->assertSame(count($tags[0]), substr_count($html, '/share-cards/'), 'not in the structured data');

        $this->assertStringNotContainsString('/share-cards/', $this->get($story->category->url())->assertOk()->getContent());
        foreach (['/', '/feed.xml', '/news-sitemap.xml', '/api/v1/articles/'.$story->slug] as $path) {
            $this->assertStringNotContainsString('share-cards', $this->get($path)->assertOk()->getContent(), $path);
        }
        preg_match_all('~<loc>([^<]+)</loc>~', $this->get('/sitemap.xml')->getContent(), $shards);
        $this->assertNotEmpty($shards[1]);
        foreach ($shards[1] as $shard) {
            $this->assertStringNotContainsString('share-cards', $this->get($shard)->getContent(), $shard);
        }
    }

    public function test_a_drawing_that_fails_sends_the_branded_card(): void
    {
        Exceptions::fake();
        $story = $this->story();
        $address = $this->address($story);
        $this->app->usePublicPath($this->storage.'/public');
        File::ensureDirectoryExists($this->storage.'/public/brand');
        File::put($this->storage.'/public/'.ShareImage::DEFAULT_PATH, 'branded card'); // and no logo to draw with

        $response = $this->get($address)->assertOk();
        $this->assertSame('branded card', $response->getContent());
        $this->assertSame('300', $response->headers->getCacheControlDirective('max-age'), 'tried again soon');
        $this->assertSame([], $this->files());
        Exceptions::assertReportedCount(1);
    }

    public function test_long_headlines_shrink_and_the_longest_are_cut_with_an_ellipsis(): void
    {
        [$large, $lines] = ShareCard::fit('Naira gains at official market');
        $this->assertSame('Naira gains at official market', implode(' ', $lines));

        $long = 'Federal High Court orders electoral commission to publish polling unit results in Imo before Friday as parties trade claims';
        [$smaller, $lines] = ShareCard::fit($long);
        $this->assertLessThan($large, $smaller);
        $this->assertSame($long, implode(' ', $lines), 'nothing is left out');

        $endless = trim(str_repeat('Senate committee questions ministry over delayed payments ', 12));
        [, $lines] = ShareCard::fit($endless);
        $this->assertStringEndsWith('…', end($lines));
        $this->assertStringStartsWith(rtrim(implode(' ', $lines), '…'), $endless);

        // One endless word is broken between letters, never drawn past the edge.
        $this->assertGreaterThan(1, count(ShareCard::fit(str_repeat('Abcdefghij', 12))[1]));
    }

    public function test_a_mark_without_a_ready_made_letter_is_drawn_clear_above_its_letter(): void
    {
        // Yoruba ọ́ and Ọ́ and Igbo ị́ have no single character. ị́ is compared with ı: its own upper dot goes.
        $heights = [];
        foreach (['ọ' => 'ọ', 'Ọ' => 'Ọ', 'ị' => 'ı'] as $letter => $bare) {
            $plain = $this->ink(ShareCard::jpeg($bare, 'News'));
            $marked = $this->ink(ShareCard::jpeg($letter."\u{301}", 'News'));
            $top = min(array_keys($plain));
            $mark = array_filter($marked, fn (int $y) => $y < $top - 1, ARRAY_FILTER_USE_KEY);
            $this->assertNotEmpty($mark, "$letter: the mark is above the letter");
            $this->assertGreaterThanOrEqual(min(array_map(min(...), $plain)) - 12, min(array_map(min(...), $mark)), "$letter: not beside it");
            $this->assertLessThanOrEqual(max(array_map(max(...), $plain)) + 12, max(array_map(max(...), $mark)), "$letter: not beside it");
            $this->assertArrayNotHasKey($top - 2, $marked, "$letter: the mark does not touch it");
            $heights[] = max(array_keys($mark)) - min(array_keys($mark));
        }
        $this->assertLessThanOrEqual(2, max($heights) - min($heights), 'the whole mark, and nothing but the mark');
    }

    /** @return array<int, non-empty-list<int>> row => columns with dark ink, in the headline's part of a card */
    private function ink(string $jpeg): array
    {
        $image = imagecreatefromstring($jpeg);
        $rows = [];
        for ($y = 136; $y < 474; $y++) {
            for ($x = 0; $x < 400; $x++) {
                if ((imagecolorat($image, $x, $y) & 0xFF) < 120) {
                    $rows[$y][] = $x;
                }
            }
        }

        return $rows;
    }

    public function test_the_font_has_every_letter_a_card_may_use(): void
    {
        $has = $this->fontCharacters((string) File::get(ShareCard::font()));
        $checked = 0;
        for ($code = 0x20; $code <= 0xFFFF; $code++) {
            if ($code >= 0xD800 && $code <= 0xDFFF) {
                continue;
            }
            if (preg_match('/^['.ShareCard::DRAWABLE.']$/u', mb_chr($code)) === 1) {
                $this->assertArrayHasKey($code, $has, sprintf('U+%04X', $code));
                $checked++;
            }
        }
        $this->assertGreaterThan(900, $checked);
        foreach (mb_str_split('ỊịỌọỤụẸẹṢṣṄṅŃńǸǹḾḿÀàÁáƁɓƊɗƘƙƳƴ₦“”‘’–—…') as $letter) {
            $this->assertMatchesRegularExpression('/^['.ShareCard::DRAWABLE.']$/u', $letter);
        }
        $this->assertFileExists(resource_path('fonts/NotoSerif-OFL.txt'));
    }

    public function test_a_headline_the_font_cannot_draw_keeps_the_branded_card(): void
    {
        foreach (['حكومة ولاية كانو', 'Budget passes 🎉'] as $title) {
            $this->assertEquals(ShareImage::default(), ShareImage::forArticle($this->story(['title' => $title])));
        }
    }

    public function test_a_rupee_amount_is_written_with_letters_so_the_story_keeps_its_card(): void
    {
        $story = $this->story(['title' => 'Royals sign pacer for ₹15 crore, a record']);
        $this->assertSame('Royals sign pacer for Rs 15 crore, a record', ShareCard::headline($story));
        $this->assertSame(ShareCard::url($story), ShareImage::forArticle($story)->url);
        $this->assertSame('For Rs 15', ShareCard::clean('For ₹ 15'));
    }

    public function test_the_headline_is_drawn_with_composed_letters_and_plain_spaces_and_hyphens(): void
    {
        $story = new Article(['title' => " Nd\u{69}\u{323}  Igbo\u{A0}na\u{2011}ari\u{323}o\u{323} go\u{AD}ọ\u{200B}mentị "]);
        $this->assertSame('Ndị Igbo na-arịọ goọmentị', ShareCard::headline($story));
    }

    public function test_opinion_and_paid_content_are_named_on_the_card(): void
    {
        $this->assertSame('Politics', ShareCard::label($this->story()));
        $this->assertSame('Politics · Opinion', ShareCard::label($this->story(['kind' => 'opinion'])));
        $this->assertSame('Politics · Sponsored', ShareCard::label($this->story(['kind' => 'sponsored', 'sponsor' => 'Acme'])));
    }

    /** @return array<int, true> the characters in a font file's Unicode table (cmap format 4) */
    private function fontCharacters(string $font): array
    {
        $u16 = fn (int $at): int => unpack('n', $font, $at)[1];
        $u32 = fn (int $at): int => unpack('N', $font, $at)[1];
        $characters = [];
        for ($i = 0; $i < $u16(4); $i++) {
            if (substr($font, 12 + 16 * $i, 4) !== 'cmap') {
                continue;
            }
            $cmap = $u32(12 + 16 * $i + 8);
            for ($j = 0; $j < $u16($cmap + 2); $j++) {
                $table = $cmap + $u32($cmap + 8 + 8 * $j);
                if ($u16($table) !== 4) {
                    continue;
                }
                $bytes = $u16($table + 6); // twice the number of ranges
                for ($k = 0; $k < $bytes; $k += 2) {
                    for ($c = $u16($table + 16 + $bytes + $k); $c <= $u16($table + 14 + $k); $c++) {
                        $characters[$c] = true;
                    }
                }
            }
        }

        return $characters;
    }
}
