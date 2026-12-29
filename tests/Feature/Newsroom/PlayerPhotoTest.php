<?php

namespace Tests\Feature\Newsroom;

use App\Enums\Role;
use App\Models\AdCreative;
use App\Models\AdPlacement;
use App\Models\Advertiser;
use App\Models\AdCampaign;
use App\Models\Article;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Media;
use App\Models\Product;
use App\Models\ShopContent;
use App\Models\User;
use App\Services\Ads\AdServer;
use App\Services\Content\Renderers\MediaImageRenderer;
use App\Services\Media\MalwareScanner;
use App\Support\ShareImage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Real photos of people from Wikimedia Commons: the point that stays in view, the credit with its links, the year, and
 * the mark "news only". SIMULATION: the answers of Commons are Http::fake (in the shape of the real extmetadata) and the
 * malware scanner is a test double.
 */
class PlayerPhotoTest extends TestCase
{
    use NewsroomApiHelpers;
    use RefreshDatabase;

    private const PAGE = 'https://commons.wikimedia.org/wiki/File:Dayo_Testman_2023.jpg';

    private const FILE = 'https://upload.wikimedia.org/wikipedia/commons/a/ab/Dayo_Testman_2023.jpg';

    private const ASK = ['file_url' => self::PAGE, 'alt' => 'Dayo Testman, football player', 'caption' => 'Dayo Testman with Harbour Rovers.'];

    /** @var array<string, string> what the file page says besides the licence and the author */
    private array $says = [];

    private string $licence = 'CC BY-SA 4.0';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNewsroom();
        Storage::fake('local');
        Storage::fake('public');
        $this->app->instance(MalwareScanner::class, new class implements MalwareScanner
        {
            public function scan(string $absolutePath): array
            {
                return ['status' => 'clean', 'detail' => 'test double'];
            }
        });
        Http::fake([
            'https://commons.wikimedia.org/*' => fn () => Http::response(['query' => ['pages' => [['title' => 'File:Dayo Testman 2023.jpg', 'imageinfo' => [[
                'url' => self::FILE, 'size' => 40000, 'mime' => 'image/jpeg', 'width' => 1300, 'height' => 1950,
                'extmetadata' => array_map(fn (string $v) => ['value' => $v], $this->says + ['LicenseShortName' => $this->licence, 'Artist' => 'Jane Example', 'LicenseUrl' => 'https://creativecommons.org/licenses/by-sa/4.0']),
            ]]]]]], 200, ['Content-Type' => 'application/json; charset=utf-8']),
            'https://upload.wikimedia.org/*' => fn () => Http::response(self::upright(), 200, ['Content-Type' => 'image/jpeg']),
        ]);
    }

    /** An upright picture: red where the head is (the top quarter), blue below. */
    private static function upright(int $width = 1300, int $height = 1950): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 0, 0, 220));
        imagefilledrectangle($image, 0, 0, $width, intdiv($height, 4), imagecolorallocate($image, 220, 0, 0));
        ob_start();
        imagejpeg($image, null, 85);

        return (string) ob_get_clean();
    }

    /** @param  array<string, mixed>  $more */
    private function photo(array $more = [], int $status = 201): Media
    {
        return Media::query()->findOrFail($this->api('POST', '/media', $more + self::ASK, $this->researchSecret)->assertStatus($status)->json('media.id'));
    }

    private function football(Media $photo, array $more = []): Article
    {
        $section = Category::query()->where('slug', 'transfer-mirror')->first() ?? $this->category('transfer-mirror', $this->category('sports'));

        return $this->published($this->desk, $section, $more + ['lead_media_id' => $photo->id, 'title' => 'Dayo Testman and his season']);
    }

    public function test_the_point_that_must_stay_in_view_is_kept_and_moves_every_cut_out(): void
    {
        $answer = $this->api('POST', '/media', ['focus' => [0.5, 0.12]] + self::ASK, $this->researchSecret)->assertCreated()->assertJsonPath('media.focus', [0.5, 0.12]);
        $photo = Media::query()->findOrFail($answer->json('media.id'));
        $html = (string) MediaImageRenderer::picture($photo, '');
        $this->assertStringContainsString('class="has-focus focus-x-50 focus-y-0 is-upright"', $html);
        $this->assertStringNotContainsString('style=', $html);
        $css = (string) file_get_contents(public_path('assets/site.css'));
        foreach (range(0, 100, 5) as $step) {
            $this->assertStringContainsString('.focus-x-'.$step.'{', $css);
            $this->assertStringContainsString('.focus-y-'.$step.'{', $css);
        }

        // The link preview is a cut-out of its own, 1200 x 630, and the head is in it.
        $story = $this->football($photo);
        $share = ShareImage::forArticle($story->load('leadMedia'));
        $this->assertSame([1200, 630, 'image/jpeg'], [$share->width, $share->height, $share->type]);
        $path = collect($photo->variants)->firstWhere('format', 'share')['path'];
        $this->assertStringContainsString($path, $share->url);
        $cut = imagecreatefromstring((string) Storage::disk('public')->get($path));
        $this->assertSame([1200, 630], [imagesx($cut), imagesy($cut)]);
        $this->assertGreaterThan(200, imagecolorat($cut, 600, 60) >> 16 & 255, 'the head is at the top');
        $this->assertGreaterThan(180, imagecolorat($cut, 600, 610) & 255, 'an upright photo stands there whole');
        foreach ([100, 1100] as $x) {
            $this->assertEqualsWithDelta(0x0B1540, imagecolorat($cut, $x, 300), 0x030303, 'on midnight blue');
        }
        // Feeds and structured data keep the whole picture.
        $this->assertStringNotContainsString('share', ShareImage::forArticle($story, false)->url);
        $this->assertStringNotContainsString($path, $photo->srcset('jpeg'));
    }

    public function test_without_the_point_everything_is_as_before(): void
    {
        $photo = $this->photo();
        $this->assertNull($photo->focus);
        $this->assertStringNotContainsString('focus', (string) MediaImageRenderer::picture($photo, ''));
        $this->assertNull(collect($photo->variants)->firstWhere('format', 'share'));
        $this->assertStringContainsString('1200.jpg', ShareImage::forArticle($this->football($photo)->load('leadMedia'))->url);
    }

    /** @return array<string, array{int, int, string, string}> width, height, point, classes */
    public static function points(): array
    {
        return [
            'upright, the head at the top' => [1000, 1500, '0.5,0.12', 'focus-x-50 focus-y-0 is-upright'],
            'upright, the middle' => [1000, 1500, '0.5,0.5', 'focus-x-50 focus-y-50 is-upright'],
            'upright, the head lower' => [1000, 1500, '0.5,0.35', 'focus-x-50 focus-y-25 is-upright'],
            'upright, the feet' => [1000, 1500, '0.5,1', 'focus-x-50 focus-y-100 is-upright'],
            'wide, at the left' => [2400, 1000, '0.1,0.3', 'focus-x-0 focus-y-30'],
            'wide, at the right' => [2400, 1000, '0.7,0.3', 'focus-x-100 focus-y-30'],
        ];
    }

    #[DataProvider('points')]
    public function test_the_cut_puts_the_point_into_the_middle_as_far_as_the_picture_goes(int $width, int $height, string $focus, string $classes): void
    {
        $media = new Media(['width' => $width, 'height' => $height, 'focus' => $focus]);
        $this->assertSame('has-focus '.$classes, $media->focusClasses());
    }

    /** @return list<array{mixed}> */
    public static function noPoints(): array
    {
        return [[[0.5]], [[0.5, 0.5, 0.5]], [[0.5, 1.2]], [[-0.1, 0.5]], [['a', 'b']], ['0.5,0.5'], [['x' => 0.5, 'y' => 0.5]], [[[0.5], 0.5]]];
    }

    #[DataProvider('noPoints')]
    public function test_a_point_is_two_numbers_from_0_to_1(mixed $focus): void
    {
        $this->api('POST', '/media', ['focus' => $focus] + self::ASK, $this->researchSecret)->assertUnprocessable();
        $this->assertSame(0, Media::query()->count());
    }

    /** @return array<string, array{int, int, ?string, array<string, string>, ?string}> width, height, point, more, classes */
    public static function boxes(): array
    {
        return [
            'upright, the head at the top' => [1000, 1500, '0.5,0.12', [], 'tm-pic tm-upright tm-x-50 tm-y-0'],
            'upright, the head lower' => [1000, 1500, '0.4,0.5', [], 'tm-pic tm-upright tm-x-40 tm-y-50'],
            'upright, no point known: the head is at the top' => [1000, 1500, null, [], 'tm-pic tm-upright tm-x-50 tm-y-0'],
            'nearly square: a wide box would cut the face' => [1100, 1000, null, [], 'tm-pic tm-upright tm-x-50 tm-y-10'],
            'wide' => [1600, 900, '0.2,0.3', [], 'tm-pic tm-wide tm-x-0 tm-y-30'],
            'wide, no point known' => [1600, 900, null, [], 'tm-pic tm-wide tm-x-50 tm-y-50'],
            'our graphic' => [1600, 900, null, ['license' => 'GRAPHIC'], 'tm-pic tm-whole'],
        ];
    }

    /** @param  array<string, string>  $more */
    #[DataProvider('boxes')]
    public function test_a_football_story_says_which_box_its_picture_needs(int $width, int $height, ?string $focus, array $more, ?string $classes): void
    {
        $photo = $this->photo();
        $photo->forceFill(['width' => $width, 'height' => $height, 'focus' => $focus] + ($more === [] ? [] : ['license' => \App\Services\Newsroom\DrawnCovers::GRAPHIC]))->save();
        $this->assertSame($classes, $this->football($photo)->pictureBox());
        $this->assertNull($this->published($this->desk, $this->category('business'), ['lead_media_id' => $photo->id])->pictureBox(), 'other news stays as it is');
    }

    public function test_cards_and_lead_on_the_football_pages_are_square_and_the_files_fit(): void
    {
        $upright = $this->photo(['focus' => [0.5, 0.12]]);
        $wide = Media::query()->create(['uuid' => (string) Str::uuid(), 'sha256' => str_repeat('a', 64), 'width' => 1600, 'height' => 900, 'variants' => array_map(fn (int $w) => ['format' => 'jpeg', 'width' => $w, 'height' => intdiv($w * 9, 16), 'path' => "media/wide/{$w}.jpg"], [480, 800, 1200, 1600])]
            + $upright->only(['status', 'original_name', 'mime', 'size', 'alt', 'credit', 'license', 'scan_status', 'uploaded_by']));
        $at = fn (int $minutes) => ['publish_at' => now()->subMinutes($minutes), 'first_published_at' => now()->subMinutes($minutes)];
        $this->football($upright, $at(5) + ['football_format' => 'wonderkids']);
        $this->football($wide, $at(10) + ['title' => 'A wide picture', 'football_format' => 'matchday']);
        $this->football($upright, $at(15) + ['title' => 'An upright picture', 'football_format' => 'matchday']);

        $front = (string) $this->get('/football')->assertOk()->assertSee('transfer-mirror.css', false)->getContent();
        $this->assertStringContainsString('<div class="lb-media tm-pic tm-upright tm-x-50 tm-y-0 tm-square">', $front);
        $this->assertStringContainsString('class="news-card-media tm-pic tm-wide tm-x-50 tm-y-50 tm-square"', $front);
        $this->assertStringContainsString('class="news-card-media tm-pic tm-upright tm-x-50 tm-y-0 tm-square"', $front);
        // A wide picture that fills a square is wider than the square: the browser is told so, and no card gets the largest file.
        $card = \Illuminate\Support\Str::before(\Illuminate\Support\Str::after($front, 'tm-wide'), '</a>');
        $this->assertStringContainsString('(min-width: 1001px) 540px', $card);
        $this->assertStringContainsString('1200.jpg 1200w', $card);
        $this->assertStringNotContainsString('1600w', $card);

        $list = (string) $this->get('/football/matchday')->assertOk()->getContent();
        $this->assertStringContainsString('<div class="tm-list">', $list);
        $this->assertStringContainsString('tm-square', $list);

        // Elsewhere the box keeps its shape and the photo stands in it whole.
        $sport = (string) $this->get('/sections/sports')->assertOk()->assertSee('transfer-mirror.css', false)->getContent();
        $this->assertStringContainsString('tm-pic tm-upright', $sport);
        $this->assertStringNotContainsString('tm-square', $sport);
        // MariaDB's search finds only saved rows: FullTextSearchTest looks at the picture there.
        if (\Illuminate\Support\Facades\DB::getDriverName() === 'sqlite') {
            $this->assertStringContainsString('class="story-row-media tm-pic tm-upright', (string) $this->get('/search?q=upright')->assertOk()->getContent());
        }

        $css = (string) file_get_contents(public_path('assets/transfer-mirror.css'));
        foreach (range(0, 100, 5) as $step) {
            $this->assertStringContainsString('.tm-x-'.$step.'{', $css);
            $this->assertStringContainsString('.tm-y-'.$step.'{', $css);
        }
        $this->assertStringContainsString('#0b1540', $css);
    }

    public function test_an_upright_photo_is_whole_on_a_football_story(): void
    {
        $photo = $this->photo(['focus' => [0.5, 0.12]]);
        $this->get($this->football($photo)->url())->assertOk()->assertSee('class="lead-figure lead-upright lead-shape-'.$this->shape($photo).'"', false);
        $css = (string) file_get_contents(public_path('assets/network.css'));
        $this->assertStringContainsString('.news-block-top .lb-media img.is-upright{object-fit:contain', $css, 'the text on the front page lead does not lie on the face');
        $this->assertMatchesRegularExpression('~\.lead-upright img\{[^}]*width:auto;height:auto;max-height:~', $css);
        // The page knows the size of the photo before the file is there, so the text under it does not jump; it is never over the cap.
        $this->assertStringContainsString('.lead-shape-'.$this->shape($photo).' img{width:min(100%,calc(min(86vh,900px)*'.rtrim(sprintf('%.2f', $this->shape($photo) / 100), '0').'))}', $css);
        $this->get($this->published($this->desk, $this->category('business'), ['lead_media_id' => $photo->id])->url())->assertOk()->assertSee('class="lead-figure"', false)->assertDontSee('lead-upright', false);
    }

    public function test_the_credit_has_the_words_the_author_asks_for_and_leads_to_the_licence_and_the_page(): void
    {
        $this->says = ['Attribution' => 'Photo: <b>Jane Example / Test Agency</b> & "Friends"', 'DateTimeOriginal' => '2023-05-04 18:22:01'];
        $photo = $this->photo();
        $this->assertSame('Photo: Jane Example / Test Agency & "Friends", CC BY-SA 4.0, via Wikimedia Commons', $photo->credit);
        $this->assertSame('https://creativecommons.org/licenses/by-sa/4.0', $photo->licence_url);
        $this->get($this->football($photo)->url())->assertOk()
            ->assertSee('Photo: Jane Example / Test Agency &amp; &quot;Friends&quot;, <a href="https://creativecommons.org/licenses/by-sa/4.0" rel="license noopener">CC BY-SA 4.0</a>, via <a href="'.self::PAGE.'" rel="noopener">Wikimedia Commons</a>', false);
        // In the text of a story too.
        $this->get($this->published($this->desk, null, ['body_format' => 'markdown', 'body' => "A line.\n\n![Alt](media:{$photo->id} \"Our words\")\n\nAnother."])->url())->assertOk()
            ->assertSee('Our words Photo taken in 2023. <span class="credit">', false)->assertSee('rel="license noopener">CC BY-SA 4.0</a>', false);
    }

    /** @return list<array{string, ?string}> */
    public static function licenceAddresses(): array
    {
        return [['http://creativecommons.org/publicdomain/zero/1.0/deed.en', 'https://creativecommons.org/publicdomain/zero/1.0/deed.en'], ['https://creativecommons.org.example.com/licenses/by/4.0', null],
            ['https://example.com/licenses/by/4.0', null], ['javascript:alert(1)', null], ['https://creativecommons.org/licenses/by/4.0"onclick="x', null], ['https://user@creativecommons.org/licenses/by/4.0', null]];
    }

    #[DataProvider('licenceAddresses')]
    public function test_only_the_pages_of_creative_commons_are_linked_as_a_licence(string $address, ?string $kept): void
    {
        $this->says = ['LicenseUrl' => $address];
        $photo = $this->photo();
        $this->assertSame($kept, $photo->licence_url);
        // Whatever stands in the database, nothing else becomes a link.
        $photo->forceFill(['licence_url' => $address, 'source_url' => 'https://example.com/wiki/File:X.jpg'])->save();
        $html = Str::between((string) $this->get($this->football($photo)->url())->getContent(), '<figcaption>', '</figcaption>');
        $this->assertSame($kept === null ? 0 : 1, substr_count($html, '<a '));
        $this->assertStringNotContainsString('example.com', $html);
    }

    public function test_a_wording_that_is_too_long_gives_way_to_the_name_and_words_are_not_said_twice(): void
    {
        $this->says = ['Attribution' => str_repeat('Long words ', 20)];
        $this->assertStringStartsWith('Photo: Jane Example, ', (string) $this->photo()->credit);
        Media::query()->delete();
        $this->says = ['Attribution' => 'Jane Example, CC BY-SA 4.0, via Wikimedia Commons'];
        $this->assertSame('Photo: Jane Example, CC BY-SA 4.0, via Wikimedia Commons', $this->photo()->credit);
    }

    /** @return list<array{string, string}> the wording on the page of the file; the credit */
    public static function wordings(): array
    {
        $name = 'Photo: Jane Example, CC BY-SA 4.0, via Wikimedia Commons';

        return [['CC BY-SA 4.0', $name], ['CC BY-SA 4.0, via Wikimedia Commons', $name], ['Wikimedia Commons', $name], ['via Wikimedia Commons / CC-BY-SA-4.0', $name], ['Creative Commons Attribution-Share Alike 4.0', $name], ['Licensed under CC BY-SA 4.0 International', $name],
            ['https://creativecommons.org/licenses/by-sa/4.0', $name], ['Photo by', $name], ['This file is licensed under the Creative Commons Attribution-Share Alike 4.0 International license.', $name], ['See above', $name], ['Attribution required', $name], ['GFDL', $name], ['© Test Agency, CC BY-SA 4.0', 'Photo: Test Agency, CC BY-SA 4.0, via Wikimedia Commons'], ['Test Agency via Wikimedia Commons', 'Photo: Test Agency via Wikimedia Commons, CC BY-SA 4.0'],
            ['CC Tester', 'Photo: CC Tester, CC BY-SA 4.0, via Wikimedia Commons']];
    }

    #[DataProvider('wordings')]
    public function test_a_wording_that_names_nobody_gives_way_to_the_name(string $asked, string $credit): void
    {
        $this->says = ['Attribution' => $asked];
        $this->assertSame($credit, $this->photo()->credit);
    }

    public function test_another_licence_written_by_staff_loses_the_old_address(): void
    {
        $photo = $this->photo();
        $this->signIn($this->staff(Role::Owner))->put(route('admin.media.update', $photo), ['alt' => $photo->alt, 'credit' => 'Photo: J. Example', 'license' => 'Bought from her'])->assertSessionHasNoErrors();
        $this->assertNull($photo->fresh()->licence_url);
        // The same file asked for again does not bring it back.
        $this->photo(status: 200);
        $this->assertSame(['Bought from her', null], [$photo->fresh()->license, $photo->fresh()->licence_url]);
    }

    /** @return array<string, array{string, ?int}> */
    public static function days(): array
    {
        return ['a day' => ['2023-05-04 18:22:01', 2023], 'a day in words' => ['Taken on <time>4 May 2019</time>', 2019], 'two years' => ['2019 or 2020', null], 'only about' => ['circa 2015', null],
            'before a year' => ['before 2015', null], 'in the future' => ['2099-01-01', null], 'nothing' => ['', null], 'a serial number' => ['120230', null]];
    }

    #[DataProvider('days')]
    public function test_the_year_of_the_photo_stands_under_it(string $date, ?int $year): void
    {
        $this->says = ['DateTimeOriginal' => $date];
        $photo = $this->photo();
        $this->assertSame($year, $photo->taken_year);
        $page = $this->get($this->football($photo)->url())->assertOk()->assertSee('Dayo Testman with Harbour Rovers.');
        $year === null ? $page->assertDontSee('Photo taken in') : $page->assertSee('Dayo Testman with Harbour Rovers. Photo taken in '.$year.'.');
        // A caption that says it is not told twice.
        $photo->forceFill(['caption' => 'Dayo Testman with Harbour Rovers in '.($year ?? 2023).'.'])->save();
        $this->app['cache']->flush();
        $this->get($this->football($photo)->url())->assertOk()->assertDontSee('Photo taken in');
    }

    public function test_a_photo_for_news_only_is_marked_by_its_page_or_by_the_engine(): void
    {
        $this->assertNull($this->photo()->news_only);
        $this->assertTrue($this->photo(['news_only' => true], 200)->news_only, 'the mark is added to a picture we have');
        $this->assertTrue($this->photo(['news_only' => false], 200)->news_only, 'and nobody takes it away through this door');
        Media::query()->delete();
        $this->says = ['Restrictions' => 'personality'];
        $this->api('POST', '/media', self::ASK, $this->researchSecret)->assertCreated()->assertJsonPath('media.news_only', true);
    }

    public function test_the_shop_adverts_and_paid_posts_refuse_a_photo_for_news_only(): void
    {
        $photo = $this->photo(['news_only' => true]);
        $photo->forceFill(['width' => 1200, 'height' => 1200])->save();
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner);

        // Adverts: chosen from the library, a fixed place on the page, and the same file sent in by an advertiser.
        $advertiser = Advertiser::query()->create(['name' => 'Acme']);
        $campaign = AdCampaign::query()->create(['advertiser_id' => $advertiser->id, 'name' => 'C', 'placements' => [array_key_first(AdPlacement::KEYS)], 'starts_at' => now(), 'ends_at' => now()->addDay(), 'created_by' => $owner->id]);
        $size = collect(\App\Models\AdCreative::SIZES)->keys()->first();
        [$w, $h] = array_map('intval', explode('x', (string) $size));
        $photo->forceFill(['width' => 4 * $w, 'height' => 4 * $h])->save();
        $this->post(route('admin.ads.creatives.store', $campaign), ['name' => 'A', 'size' => $size, 'media_id' => $photo->id, 'click_url' => 'https://example.com'])->assertSessionHasErrors('media_id');
        $this->put(route('admin.placements.update', array_key_first(AdPlacement::KEYS)), ['enabled' => 1, 'media_id' => $photo->id, 'link_url' => 'https://example.com', 'sponsor' => 'Acme'])->assertSessionHasErrors('media_id');
        $copy = Media::query()->create(['uuid' => (string) Str::uuid(), 'news_only' => null] + $photo->only(['status', 'original_name', 'mime', 'size', 'width', 'height', 'sha256', 'alt', 'credit', 'license', 'scan_status', 'variants', 'uploaded_by']));
        $this->assertTrue($copy->isNewsOnly(), 'the same file under another number');
        $creative = $campaign->creatives()->create(['name' => 'B', 'size' => $size, 'media_id' => $copy->id, 'click_url' => 'https://example.com', 'created_by' => $owner->id]);
        $this->post(route('admin.ads.creatives.decide', [$creative, 'approve']))->assertSessionHasErrors('creative');
        $copy->forceFill(['sha256' => str_repeat('c', 64)])->save();

        // The shop: a picture in a page of the shop, and the same file as a product picture.
        \App\Models\ShopContent::query()->create(['spot' => 'front', 'content' => ['blocks' => [['kind' => 'picture', 'media' => $photo->id, 'alt' => 'x']]], 'user_id' => $owner->id]);
        $this->post(route('admin.shop.content.publish', 'front'))->assertSessionHasErrors('content');
        $this->assertStringContainsString('news only', session('errors')->first('content'));
        $file = UploadedFile::fake()->createWithContent('p.jpg', self::upright());
        try {
            \App\Http\Controllers\Admin\ProductController::picture($file, 'A shirt', $owner, app(\App\Services\Media\MediaIngestor::class));
            $this->fail('The shop took a photo for news only.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString('news only', $e->getMessage());
        }

        // Paid posts: as the cover and in the text. News may show it.
        $form = ['category_id' => $this->category('business')->id, 'title' => 'A post', 'excerpt' => 'A summary', 'body' => 'Words.', 'body_format' => 'markdown', 'kind' => 'sponsored', 'sponsor' => 'Acme', 'status' => 'draft'];
        $this->post(route('admin.store'), ['lead_media_id' => $photo->id] + $form)->assertSessionHasErrors('lead_media_id');
        $this->post(route('admin.store'), ['body' => "Words.\n\n![x](media:{$photo->id})"] + $form)->assertSessionHasErrors('body');
        $this->post(route('admin.store'), ['lead_media_id' => $photo->id, 'kind' => 'news'] + $form)->assertSessionHasNoErrors();
    }

    public function test_a_graphic_made_with_such_a_photo_is_for_news_only_too(): void
    {
        config(['news_engine.token' => 'research-pc']);
        $photo = $this->photo(['news_only' => true]);
        $image = imagecreatetruecolor(1600, 900);
        ob_start();
        imagepng($image);
        $id = $this->api('POST', '/media/graphic', ['section' => 'transfer-mirror', 'image' => base64_encode((string) ob_get_clean()), 'alt' => 'Graphic of a move', 'photo' => $photo->id], $this->researchSecret)->assertCreated()->json('media.id');
        $graphic = Media::query()->findOrFail($id);
        $this->assertTrue($graphic->news_only);
        $this->assertSame($photo->licence_url, $graphic->licence_url);
        $this->get($this->football($graphic)->url())->assertOk()->assertSee('rel="license noopener">CC BY-SA 4.0</a>', false);
    }

    /** @return list<string> the pages where something is sold with this photo, by name */
    private function sellWith(Media $photo, User $owner): array
    {
        $campaign = AdCampaign::query()->create(['advertiser_id' => Advertiser::query()->create(['name' => 'Acme'])->id, 'name' => 'Spring', 'created_by' => $owner->id]);
        $campaign->forceFill(['status' => 'approved', 'approved_by' => $owner->id, 'approved_at' => now()])->save();
        $creative = $campaign->creatives()->create(['name' => 'Banner', 'size' => '300x250', 'media_id' => $photo->id, 'click_url' => 'https://example.com', 'created_by' => $owner->id]);
        $creative->forceFill(['status' => 'approved', 'approved_by' => $owner->id, 'approved_at' => now()])->save();
        AdPlacement::query()->create(['key' => 'listing-inline', 'label' => 'Section listings, after the stories', 'enabled' => true, 'media_id' => $photo->id, 'link_url' => 'https://example.com', 'sponsor' => 'Acme']);
        $product = Product::query()->create(['name' => 'Example shirt', 'slug' => 'example-shirt', 'type' => 'clothing', 'price_minor' => 4100, 'currency' => 'USD', 'options' => ['M' => 5], 'published' => true, 'sku' => 'EX-001', 'media_id' => $photo->id, 'pictures' => ['back' => $photo->id]]);
        ShopContent::query()->create(['spot' => 'front', 'content' => ['blocks' => [['kind' => 'picture', 'media' => $photo->id, 'alt' => 'x']]], 'user_id' => $owner->id, 'published_at' => now()]);
        $paid = $this->published($this->staff(Role::Editor), $this->category('business'), ['title' => 'A paid post', 'kind' => 'sponsored', 'sponsor' => 'Acme', 'lead_media_id' => $photo->id, 'body_format' => 'markdown', 'body' => "Words.\n\n![x](media:{$photo->id})\n\nMore."]);

        return [$product->url(), route('shop'), $paid->url()];
    }

    /** How often readers' pages show this picture, and how many questions they ask the media table. @param  list<string>  $pages @return array{list<int>, int} */
    private function shown(array $pages, Media $photo): array
    {
        $asked = 0;
        $this->app['cache']->flush();
        DB::listen(function ($query) use (&$asked) {
            $asked += str_contains($query->sql, '"media"') ? 1 : 0;
        });
        auth()->logout();
        $found = array_map(fn (string $page) => substr_count((string) $this->get($page)->assertOk()->getContent(), $photo->uuid), $pages);

        return [$found, $asked];
    }

    public function test_a_photo_that_becomes_news_only_later_is_no_longer_shown_where_something_is_sold(): void
    {
        $photo = $this->photo();
        $owner = $this->staff(Role::Owner);
        $pages = $this->sellWith($photo, $owner);
        $news = $this->football($photo);
        $place = fn () => (string) view('partials.placement', ['placement' => AdPlacement::query()->with('media')->first(), 'slot' => 'none'])->render();
        $ads = function () {
            $this->app['cache']->flush();

            return count((new \ReflectionMethod(AdServer::class, 'candidates'))->invoke(app(AdServer::class), 'article-inline'));
        };
        [$before, $askedBefore] = $this->shown($pages, $photo);
        $this->assertNotContains(0, $before, 'the photo is in the shop and in the paid post');
        $this->assertSame([1, true], [$ads(), str_contains($place(), $photo->uuid)]);

        $this->photo(['news_only' => true], 200);
        [$after, $askedAfter] = $this->shown($pages, $photo);
        $this->assertSame([0, 0, 0], $after);
        $this->assertLessThanOrEqual($askedBefore, $askedAfter, 'no question more for a reader');
        $this->assertSame([0, ''], [$ads(), trim($place())]);
        $this->assertStringContainsString($photo->uuid, (string) $this->get($news->url())->getContent(), 'news still shows it');

        // Nothing of the owner's is switched off or deleted.
        $this->assertSame([$photo->id, 'approved'], [AdCreative::query()->first()->media_id, AdCreative::query()->first()->status]);
        $this->assertSame([$photo->id, true], [AdPlacement::query()->first()->media_id, AdPlacement::query()->first()->enabled]);
        $this->assertSame([$photo->id, ['back' => $photo->id], true], [Product::query()->first()->media_id, Product::query()->first()->pictures, Product::query()->first()->published]);

        // One line in the log, and a note for staff that names the places.
        $line = AuditLog::query()->where('event', 'media.news_only')->get();
        $this->assertCount(1, $line);
        $page = $this->signIn($owner)->get(route('admin.media.edit', $photo))->assertOk()->assertSee('News only.')->assertSee('It is no longer shown in');
        foreach (['Spring', 'Section listings, after the stories', 'Example shirt', 'front', 'A paid post'] as $where) {
            $this->assertStringContainsString($where, (string) $line[0]->context['used_in']);
            $page->assertSee($where);
        }
        // The screens of the advert, the product and the post say it too, and the post keeps what was chosen.
        foreach ([route('admin.ads.campaign', AdCampaign::query()->first()), route('admin.shop.edit', Product::query()->first())] as $screen) {
            $this->get($screen)->assertOk()->assertSee('News only: not shown');
        }
        $this->get(route('admin.edit', Article::query()->where('kind', 'sponsored')->first()))->assertOk()->assertSee('News only: not shown')->assertSee('#'.$photo->id.' · Approved');
        $this->photo(['news_only' => true], 200);
        $this->assertSame(1, AuditLog::query()->where('event', 'media.news_only')->count(), 'said once');
    }

    public function test_the_sitemap_and_the_membership_page_leave_the_photo_out_too(): void
    {
        $photo = $this->photo();
        $this->sellWith($photo, $this->staff(Role::Owner));
        \App\Models\Setting::put('about.photo_media_id', $photo->id);
        $pictures = function () use ($photo): array {
            $this->app['cache']->flush();
            $entries = (new \ReflectionMethod(\App\Services\Seo\SitemapService::class, 'articles'))->invoke(app(\App\Services\Seo\SitemapService::class), 0);

            return [substr_count((string) json_encode(iterator_to_array($entries, false)), $photo->uuid), \App\Support\Members::photo()?->id, \App\Support\Rooms::aboutPhoto()?->id];
        };
        $this->assertSame([1, $photo->id, $photo->id], $pictures());
        $this->photo(['news_only' => true], 200);
        $this->assertSame([0, null, $photo->id], $pictures());
    }

    public function test_a_paid_post_with_such_a_photo_can_still_be_corrected_and_archived(): void
    {
        $photo = $this->photo();
        $this->sellWith($photo, $owner = $this->staff(Role::Owner));
        $this->photo(['news_only' => true], 200);
        $workflow = app(\App\Services\Editorial\ArticleWorkflow::class);
        $post = Article::query()->where('kind', 'sponsored')->firstOrFail();
        $post = $workflow->update($owner, $post, ['excerpt' => 'A corrected summary of the paid post.'] + $workflow->currentInput($post), $post->revision);
        $post = $workflow->update($owner, $post, ['status' => 'archived'] + $workflow->currentInput($post), $post->revision);
        $this->assertSame(['archived', $photo->id], [$post->status->value, $post->lead_media_id]);

        // Chosen anew it is refused: another such photo, or a news story that becomes a paid post.
        $other = Media::query()->create(['uuid' => (string) Str::uuid(), 'sha256' => str_repeat('e', 64)] + $photo->only(['status', 'original_name', 'mime', 'size', 'width', 'height', 'alt', 'credit', 'license', 'scan_status', 'variants', 'uploaded_by']));
        $other->forceFill(['news_only' => true])->save();
        $news = $this->published($this->staff(Role::Editor), $this->category('business'), ['title' => 'A news story', 'lead_media_id' => $photo->id]);
        foreach ([[$post, ['lead_media_id' => $other->id]], [$news, ['kind' => 'sponsored', 'sponsor' => 'Acme']]] as [$story, $change]) {
            try {
                $workflow->update($owner, $story, $change + $workflow->currentInput($story), $story->revision);
                $this->fail('a photo for news only was taken for a paid post');
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertSame([Media::NEWS_ONLY], $e->errors()['lead_media_id'] ?? null);
            }
        }
    }

    public function test_the_mark_reaches_every_copy_of_the_file(): void
    {
        $photo = $this->photo();
        $copy = Media::query()->create(['uuid' => (string) Str::uuid()] + $photo->only(['status', 'original_name', 'mime', 'size', 'width', 'height', 'sha256', 'alt', 'credit', 'license', 'scan_status', 'variants', 'uploaded_by']));
        $this->photo(['news_only' => true], 200);
        $this->assertTrue($copy->fresh()->news_only);
        // The same file, thrown away and uploaded again, has it from the start.
        DB::table('media')->update(['status' => Media::REJECTED]);
        $new = app(\App\Services\Media\MediaIngestor::class)->ingest(UploadedFile::fake()->createWithContent('p.jpg', self::upright()), $this->staff(Role::Owner), []);
        $this->assertSame([$photo->sha256, true], [$new->sha256, $new->news_only]);
    }

    public function test_a_file_that_a_person_uploaded_is_marked_too_and_still_refused_to_the_engine(): void
    {
        $own = app(\App\Services\Media\MediaIngestor::class)->ingest(UploadedFile::fake()->createWithContent('p.jpg', self::upright()), $this->staff(Role::Owner), []);
        $this->api('POST', '/media', ['news_only' => true] + self::ASK, $this->researchSecret)->assertStatus(409)->assertJsonPath('error.code', 'duplicate');
        $this->assertTrue($own->fresh()->news_only);
    }

    private function graphicOf(Media $photo, int $status = 201): Media
    {
        config(['news_engine.token' => 'research-pc']);
        $image = imagecreatetruecolor(1600, 900);
        ob_start();
        imagepng($image);

        return Media::query()->findOrFail($this->api('POST', '/media/graphic', ['section' => 'transfer-mirror', 'image' => base64_encode((string) ob_get_clean()), 'alt' => 'Graphic of a move', 'photo' => $photo->id], $this->researchSecret)->assertStatus($status)->json('media.id'));
    }

    public function test_a_graphic_follows_its_photo_to_news_only(): void
    {
        $photo = $this->photo();
        $graphic = $this->graphicOf($photo);
        $this->assertSame([null, $photo->id], [$graphic->news_only, $graphic->made_from_id]);
        $this->photo(['news_only' => true], 200);
        $this->assertTrue($graphic->fresh()->news_only, 'the photo became news only later');

        // Handed in again: a graphic that did not know its photo learns it, and the mark, but never loses one.
        $graphic->forceFill(['news_only' => null, 'made_from_id' => null, 'licence_url' => null])->save();
        $again = $this->graphicOf($photo, 200);
        $this->assertSame([$graphic->id, true, $photo->id, $photo->licence_url], [$again->id, $again->news_only, $again->made_from_id, $again->licence_url]);
        DB::table('media')->where('id', $photo->id)->update(['news_only' => null, 'sha256' => str_repeat('d', 64)]);
        $this->assertTrue($this->graphicOf($photo, 200)->news_only);
    }

    public function test_the_mark_of_a_graphic_is_there_before_it_is_approved(): void
    {
        $photo = $this->photo(['news_only' => true]);
        $seen = [];
        Media::updating(function (Media $media) use (&$seen) {
            if ($media->isDirty('status') && $media->status === Media::APPROVED) {
                $seen[] = [$media->news_only, $media->licence_url, $media->made_from_id];
            }
        });
        $this->graphicOf($photo);
        $this->assertSame([[true, $photo->licence_url, $photo->id]], $seen);
    }

    public function test_a_photo_we_have_comes_back_with_the_words_it_has(): void
    {
        $photo = $this->photo();
        $story = $this->football($photo);
        $other = ['alt' => 'Dayo Testman on the pitch', 'caption' => 'Dayo Testman at training.', 'focus' => [0.5, 0.12]] + self::ASK;
        $this->api('POST', '/media', $other, $this->researchSecret)->assertOk()->assertJsonPath('created', false)
            ->assertJsonPath('media.id', $photo->id)->assertJsonPath('media.alt', self::ASK['alt'])->assertJsonPath('media.caption', self::ASK['caption'])->assertJsonPath('texts_kept', true);
        $this->assertSame([self::ASK['alt'], self::ASK['caption'], '0.5,0.12'], [$photo->fresh()->alt, $photo->fresh()->caption, $photo->fresh()->focus]);
        Storage::disk('public')->assertExists(collect($photo->fresh()->variants)->firstWhere('format', 'share')['path']);
        // A point that is there stays: other stories are cut by it.
        $this->photo(['focus' => [0.5, 0.9]], 200);
        $this->assertSame('0.5,0.12', $photo->fresh()->focus);
        $this->api('POST', '/media', self::ASK, $this->researchSecret)->assertOk()->assertJsonPath('texts_kept', false);
        $this->get($story->url())->assertOk()->assertSee(self::ASK['caption']);
    }

    public function test_the_site_works_before_the_new_columns_are_there(): void
    {
        $file = database_path('migrations/2026_12_31_0202_photo_facts.php');
        $migration = require $file;
        $link = require database_path('migrations/2026_12_31_0203_photo_of_a_graphic.php');
        $link->down();
        $migration->down();
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('media', 'focus'));
        Media::forgetReady();
        $photo = $this->photo(['focus' => [0.5, 0.12], 'news_only' => true]);
        $this->assertFalse($photo->isNewsOnly());
        $this->get($this->football($photo)->url())->assertOk();
        $sold = $this->sellWith($photo, $this->staff(Role::Owner));
        foreach (['/', '/sections/sports', '/football', ...$sold] as $address) {
            $this->get($address)->assertOk();
        }
        $migration->up();
        $migration->up();
        $link->up();
        $link->up();
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('media', 'made_from_id'));
        $this->assertNull($photo->fresh()->focus);
        $photo->forceFill(['news_only' => true])->save();
        $migration->down();
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('media', 'news_only'), 'what is in use is not thrown away');
    }

    /** Width in per cent of the height, down to the next step of five. */
    private function shape(Media $photo): int
    {
        return intdiv((int) floor($photo->width / $photo->height * 100), 5) * 5;
    }
}
