<?php

namespace Tests\Feature\Newsroom;

use App\Models\Article;
use App\Models\AuditLog;
use App\Models\Media;
use App\Services\Media\MalwareScanner;
use App\Services\Newsroom\DrawnCovers;
use App\Services\Newsroom\EditorialGates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * POST /media/graphic: a picture that our own news engine drew from the facts of a football story. SIMULATION: source
 * pages are Http::fake answers and the malware scanner is a test double.
 */
class GraphicCoverTest extends TestCase
{
    use NewsroomApiHelpers;
    use RefreshDatabase;

    private const ALT = 'Transfer Mirror graphic: Dayo Testman moves from Harbour Rovers to Northgate Athletic';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNewsroom();
        config(['news_engine.token' => 'research-pc']);
        $this->category('transfer-mirror', $this->category('sports'));
        Storage::fake('local');
        Storage::fake('public');
        $this->scanner('clean');
        $this->fakeWeb();
    }

    private function scanner(string $status): void
    {
        $this->app->instance(MalwareScanner::class, new class($status) implements MalwareScanner
        {
            public function __construct(private readonly string $status) {}

            public function scan(string $absolutePath): array
            {
                return ['status' => $this->status, 'detail' => 'test double'];
            }
        });
    }

    private static function picture(int $width = 1600, int $height = 900, string $type = 'png', int $red = 11): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, $red, 21, 64));
        ob_start();
        match ($type) {
            'png' => imagepng($image), 'jpeg' => imagejpeg($image), 'webp' => imagewebp($image), 'gif' => imagegif($image)
        };

        return (string) ob_get_clean();
    }

    private function graphic(array $data = [], ?string $secret = null)
    {
        return $this->api('POST', '/media/graphic', $data + ['section' => 'transfer-mirror', 'image' => base64_encode(self::picture()), 'alt' => self::ALT, 'photo' => null], $secret ?? $this->researchSecret);
    }

    private function photo(array $change = []): Media
    {
        return Media::query()->create($change + ['uuid' => (string) Str::uuid(), 'status' => Media::APPROVED, 'original_name' => 'x.jpg', 'mime' => 'image/jpeg', 'size' => 10, 'width' => 1600, 'height' => 900, 'sha256' => hash('sha256', Str::random()),
            'alt' => 'A striker runs with the ball', 'credit' => 'Photo: A Tester, CC BY-SA 4.0, via Wikimedia Commons', 'license' => 'CC BY-SA 4.0', 'source_url' => 'https://commons.wikimedia.org/wiki/File:Striker.jpg',
            'scan_status' => 'clean', 'variants' => [['format' => 'jpeg', 'width' => 1200, 'height' => 675, 'path' => 'media/x/1200.jpg']],
            'uploaded_by' => app(\App\Services\Newsroom\NewsroomAccount::class)->find()->id]);
    }

    public function test_a_graphic_is_checked_drawn_again_and_stored_once_as_our_own(): void
    {
        foreach (['png', 'jpeg'] as $type) {
            $bytes = self::picture(type: $type)."<?php echo 'hidden';";
            $answer = $this->graphic(['image' => base64_encode($bytes)])->assertCreated()->assertJsonPath('media.approved', true)->assertJsonPath('created', true);
            $media = Media::query()->findOrFail($answer->json('media.id'));
            $this->assertSame(['The Naija Mirror', DrawnCovers::GRAPHIC, null, null, self::ALT, 1600, 900], [$media->credit, $media->license, $media->source_url, $media->caption, $media->alt, $media->width, $media->height]);
            $this->assertMatchesRegularExpression('/^graphic-[0-9a-f]{12}\.(png|jpg)$/', $media->original_name);
            foreach ($media->variants as $variant) {
                $this->assertStringNotContainsString('hidden', Storage::disk('public')->get($variant['path']));
            }
            $this->graphic(['image' => base64_encode($bytes)])->assertOk()->assertJsonPath('created', false)->assertJsonPath('media.id', $media->id);
            $this->graphic(['image' => base64_encode($bytes), 'alt' => 'Another text for the same picture'])->assertStatus(409)->assertJsonPath('error.code', 'image_in_use');
        }
        $this->assertSame(2, Media::query()->count());
        $this->assertSame(2, AuditLog::query()->where('event', 'newsroom.graphic_taken')->count());
    }

    public function test_only_the_key_of_our_own_engine_with_the_right_for_media(): void
    {
        $this->graphic(secret: 'nonsense')->assertUnauthorized();
        $this->graphic(secret: $this->verifySecret)->assertForbidden();
        foreach (['another-desk', ''] as $name) {
            config(['news_engine.token' => $name]);
            $this->graphic()->assertForbidden()->assertJsonPath('error.code', 'engine_only');
        }
        $this->assertSame(0, Media::query()->count());
    }

    public function test_a_football_engine_of_its_own_is_the_only_one_that_hands_in_graphics(): void
    {
        [, $footballSecret] = \App\Models\NewsroomToken::issue('football-pc', ['stories:submit', 'media:submit', 'stories:read'], 90);
        [, $weakSecret] = \App\Models\NewsroomToken::issue('football-reader', ['stories:read'], 90);
        // One engine: only its key, as before.
        $this->graphic(secret: $footballSecret)->assertForbidden()->assertJsonPath('error.code', 'engine_only');
        $this->graphic()->assertCreated();
        // Two engines: graphics are for football only, so the key of the live newsroom loses this right and no other key gets it.
        config(['news_engine.football.token_prefix' => 'football-pc']);
        $this->graphic(['image' => base64_encode(self::picture(red: 12))])->assertForbidden()->assertJsonPath('error.code', 'engine_only');
        $this->graphic(['image' => base64_encode(self::picture(red: 12))], $footballSecret)->assertCreated();
        $this->graphic(['section' => 'business', 'image' => base64_encode(self::picture(red: 13))], $footballSecret)->assertUnprocessable();
        config(['news_engine.token' => '']);
        $this->graphic(['image' => base64_encode(self::picture(red: 14))], $footballSecret)->assertCreated();
        // The same name for both engines is a mistake on the server, and then nobody has the right.
        config(['news_engine.token' => 'football-pc']);
        $this->graphic(['image' => base64_encode(self::picture(red: 15))], $footballSecret)->assertForbidden()->assertJsonPath('error.code', 'engine_unclear');
        // The name alone is not enough: the key needs the right for media too.
        config(['news_engine.token' => 'research-pc', 'news_engine.football.token_prefix' => 'football-reader']);
        $this->graphic(['image' => base64_encode(self::picture(red: 16))], $weakSecret)->assertForbidden();
        $this->assertSame(3, Media::query()->count());
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function refused(): array
    {
        $data = fn (string $bytes) => ['image' => base64_encode($bytes)];

        return [
            'another section' => [['section' => 'business'], 'section'],
            'no section' => [['section' => null], 'section'],
            'no alt text' => [['alt' => null], 'alt'],
            'nothing said about a photo' => [['photo' => 'absent'], 'photo'],
            'not base64' => [['image' => '%%%%'], 'not_an_image'],
            'a page' => [$data('<html><script>alert(1)</script></html>'), 'not_an_image'],
            'an SVG' => [$data('<svg xmlns="http://www.w3.org/2000/svg" width="1600" height="900"/>'), 'not_an_image'],
            'a GIF' => [$data(self::picture(type: 'gif')), 'not_an_image'],
            'a WebP' => [$data(self::picture(type: 'webp')), 'not_an_image'],
            'a picture that is cut off' => [$data(substr(self::picture(type: 'png'), 0, 60)), 'file'],
            'too small' => [$data(self::picture(800, 450)), 'wrong_size'],
            'too tall for a cover' => [$data(self::picture(1200, 1500)), 'wrong_size'],
            'too many pixels' => [$data(self::picture(4000, 2250)), 'wrong_size'],
            'too many bytes' => [$data(self::picture().str_repeat('x', 8_000_000)), 'image'],
            'an address in the alt text' => [['alt' => 'Read more at https://example.com today'], 'text_refused'],
            'an unknown photo' => [['photo' => 999], 'photo_refused'],
        ];
    }

    #[DataProvider('refused')]
    public function test_everything_else_is_refused_and_nothing_is_stored(array $change, string $why): void
    {
        $data = $change + ['section' => 'transfer-mirror', 'image' => base64_encode(self::picture()), 'alt' => self::ALT, 'photo' => null];
        if ($data['photo'] === 'absent') {
            unset($data['photo']);
        }
        $answer = $this->api('POST', '/media/graphic', $data, $this->researchSecret)->assertUnprocessable();
        $this->assertTrue($answer->json('error.code') === $why || $answer->json('errors.'.$why) !== null, (string) $answer->getContent());
        $this->assertSame(0, Media::query()->count());
    }

    public function test_the_photo_in_a_graphic_keeps_its_credit_and_licence(): void
    {
        $photo = $this->photo();
        $media = Media::query()->findOrFail($this->graphic(['photo' => $photo->id])->assertCreated()->json('media.id'));
        $this->assertSame([$photo->credit, DrawnCovers::GRAPHIC.', with a photo under CC BY-SA 4.0', $photo->source_url], [$media->credit, $media->license, $media->source_url]);
        $this->assertStringContainsString('made with the photo', (string) $media->caption);
        // The same picture cannot be sent again as one without a photo.
        $this->graphic()->assertStatus(409)->assertJsonPath('error.code', 'image_in_use');
    }

    public function test_a_photo_without_credit_or_licence_is_refused(): void
    {
        $other = $this->staff()->id;
        foreach ([['credit' => null], ['credit' => ' '], ['license' => null], ['license' => 'CC BY-NC 4.0'], ['license' => DrawnCovers::GRAPHIC], ['source_url' => null], ['status' => Media::REJECTED], ['status' => Media::STAGING], ['uploaded_by' => $other]] as $i => $change) {
            $photo = $this->photo($change);
            $this->graphic(['photo' => $photo->id])->assertUnprocessable()->assertJsonPath('error.code', 'photo_refused');
        }
        $this->assertSame(0, Media::query()->where('license', 'like', DrawnCovers::GRAPHIC.',%')->count());
    }

    public function test_the_scanner_and_an_editor_have_the_last_word(): void
    {
        $this->scanner('infected');
        $this->graphic()->assertUnprocessable();
        $this->assertSame(0, Media::query()->count());
        $this->scanner('error');
        $id = $this->graphic()->assertCreated()->assertJsonPath('media.approved', false)->json('media.id');
        $this->scanner('clean');
        $this->graphic()->assertOk()->assertJsonPath('media.approved', true)->assertJsonPath('media.id', $id);
        Media::query()->findOrFail($id)->forceFill(['status' => Media::REJECTED])->save();
        $this->graphic()->assertStatus(409)->assertJsonPath('error.code', 'previously_rejected');
    }

    public function test_there_is_a_limit_for_each_hour(): void
    {
        config(['newsroom_api.media.graphics_per_hour' => 2]);
        foreach ([1, 2] as $red) {
            $this->graphic(['image' => base64_encode(self::picture(red: $red))])->assertCreated();
        }
        $this->graphic(['image' => base64_encode(self::picture(red: 3))])->assertStatus(429)->assertHeader('Retry-After')->assertJsonPath('error.code', 'graphic_hourly_limit');
        $this->travel(61)->minutes();
        $this->graphic(['image' => base64_encode(self::picture(red: 3))])->assertCreated();
    }

    public function test_a_football_story_wears_it_on_its_page_and_in_link_previews_and_no_other_story_can(): void
    {
        $media = Media::query()->findOrFail($this->graphic(['photo' => $this->photo()->id])->json('media.id'));
        $gates = app(EditorialGates::class);
        $why = fn (string $section) => implode(' ', $gates->g5Rights($gates->withCover($this->validPackage(['section' => $section, 'image_media_id' => $media->id])))->reasons);
        $this->assertStringContainsString('the image licence is not allowed', $why('business'));
        $this->assertSame('', $why('transfer-mirror'));

        $package = $this->verifiedPackage(['section' => 'transfer-mirror', 'image_media_id' => $media->id,
            'headline' => 'Dayo Testman trains with the team before the cup final', 'summary' => 'The striker trained before the match, and the coach was pleased with him.']);
        $article = Article::query()->findOrFail($this->api('POST', '/packages/'.$package.'/publish', [], $this->publishSecret)->assertOk()->json('article.id'));
        $html = (string) $this->get($article->url())->assertOk()->assertSee(self::ALT)->assertSeeText($media->credit)->getContent();
        foreach (['property="og:image"', 'name="twitter:image"'] as $tag) {
            $this->assertMatchesRegularExpression('~<meta '.$tag.' content="[^"]*'.$media->uuid.'[^"]*"~', $html);
        }
        $this->assertTrue(DrawnCovers::isGraphic($media));
    }
}
