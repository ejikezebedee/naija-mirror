<?php

namespace Tests\Feature\Newsroom;

use App\Enums\Role;
use App\Models\Article;
use App\Models\AuditLog;
use App\Models\Media;
use App\Services\Media\MalwareScanner;
use App\Services\Media\MediaPublisher;
use App\Support\ShareCard;
use App\Support\StoryCover;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * POST /media/cover: the site's own cover, drawn by the server from the headline. No picture is ever taken from the
 * caller. SIMULATION: source pages are Http::fake answers and the malware scanner is a test double.
 */
class DrawnCoverTest extends TestCase
{
    use NewsroomApiHelpers;
    use RefreshDatabase;

    private const HEADLINE = 'Central Bank of Nigeria raises benchmark rate to 27.5 per cent';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNewsroom();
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

    private function cover(array $data = [], ?string $secret = null)
    {
        return $this->api('POST', '/media/cover', $data + ['headline' => self::HEADLINE, 'desk' => 'nigeria'], $secret ?? $this->researchSecret);
    }

    public function test_a_cover_is_drawn_approved_and_made_only_once(): void
    {
        $id = $this->cover()->assertCreated()->assertJsonPath('media.approved', true)->assertJsonPath('created', true)->json('media.id');
        $media = Media::query()->findOrFail($id);
        $this->assertSame([1600, 900, 'The Naija Mirror', StoryCover::LICENCE, null], [$media->width, $media->height, $media->credit, $media->license, $media->source_url]);
        $this->assertStringNotContainsString('27.5', $media->alt);
        $this->assertTrue(AuditLog::query()->where('event', 'newsroom.cover_drawn')->exists());
        $this->cover()->assertOk()->assertJsonPath('created', false)->assertJsonPath('media.id', $id);
        $this->assertNotSame($id, $this->cover(['desk' => 'igbo'])->assertCreated()->json('media.id'));
    }

    public function test_a_story_with_a_drawn_cover_is_published_with_it(): void
    {
        $media = $this->cover()->assertCreated()->json('media.id');
        $package = $this->verifiedPackage(['image_media_id' => $media]);
        $article = Article::query()->findOrFail($this->api('POST', '/packages/'.$package.'/publish', [], $this->publishSecret)->assertOk()->json('article.id'));
        $this->assertSame($media, (int) $article->lead_media_id);
        $this->get('/news/'.$article->slug)->assertOk()->assertSee('The Naija Mirror');
    }

    public function test_a_drawn_cover_on_top_of_a_page_is_a_headline_panel_without_the_picture(): void
    {
        $media = $this->cover()->assertCreated()->json('media.id');
        $package = $this->verifiedPackage(['image_media_id' => $media]);
        $article = Article::query()->findOrFail($this->api('POST', '/packages/'.$package.'/publish', [], $this->publishSecret)->assertOk()->json('article.id'));
        $page = $article->category->url();
        $html = $this->get($page)->assertOk()->getContent();
        $this->assertStringContainsString('<div class="lead-block no-media', $html);
        $this->assertStringNotContainsString(Media::query()->findOrFail($media)->uuid, $html, 'the headline is not shown a second time as a picture');

        // An ordinary photo keeps the large frame with the headline panel over it.
        Media::query()->findOrFail($media)->forceFill(['license' => 'Staff photo'])->save();
        $this->app['cache']->flush();
        $html = $this->get($page)->assertOk()->getContent();
        $this->assertStringContainsString('<div class="lead-block', $html);
        $this->assertStringNotContainsString('no-media', $html);
        $this->assertStringContainsString(Media::query()->findOrFail($media)->uuid, $html);

        $css = (string) file_get_contents(public_path('assets/network.css'));
        // On phones every top picture fills the screen from edge to edge, also where a smaller file is offered (sections).
        $this->assertStringContainsString('.mirror-edition .news-block-top .lb-media{order:-1;align-self:stretch}', $css);
    }

    public function test_only_the_research_token_may_ask(): void
    {
        $this->cover(secret: 'nonsense')->assertUnauthorized();
        $this->cover(secret: $this->verifySecret)->assertForbidden();
        $this->cover(secret: $this->publishSecret)->assertForbidden();
        $this->assertSame(0, Media::query()->count());
    }

    public function test_wrong_requests_make_no_picture(): void
    {
        foreach ([['headline' => 'Short'], ['headline' => str_repeat('a ', 100)], ['desk' => 'mars'], ['headline' => ['x']], ['headline' => 'A headline with <script>alert(1)</script> in it']] as $bad) {
            $this->cover($bad)->assertStatus(422);
        }
        $this->cover(['headline' => 'أخبار اليوم من نيجيريا والعالم العربي كله'])->assertStatus(422)->assertJsonPath('error.code', 'not_drawable');
        $this->assertSame(0, Media::query()->count());
    }

    public function test_an_unscanned_cover_is_not_approved_and_a_rejected_one_stays_away(): void
    {
        $this->scanner('error');
        $id = $this->cover()->assertCreated()->assertJsonPath('media.approved', false)->json('media.id');
        $this->scanner('clean');
        $this->cover()->assertOk()->assertJsonPath('media.id', $id)->assertJsonPath('media.approved', true);
        app(MediaPublisher::class)->reject(Media::query()->findOrFail($id), $this->staff(Role::Owner), 'not this one');
        $this->cover()->assertStatus(409)->assertJsonPath('error.code', 'previously_rejected');
    }

    public function test_the_licence_word_alone_opens_no_door(): void
    {
        $media = Media::query()->findOrFail($this->cover()->json('media.id'));
        $media->forceFill(['source_url' => 'https://commons.wikimedia.org/wiki/File:Other.jpg'])->save();
        $this->api('POST', '/packages', $this->validPackage(['image_media_id' => $media->id]), $this->researchSecret)->assertStatus(422);
    }

    public function test_the_word_of_every_desk_stays_clear_of_the_name_of_the_site(): void
    {
        $name = StoryCover::WIDTH - 100 - ShareCard::width('The Naija Mirror', 34);
        foreach (StoryCover::DESKS as $desk => [$word]) {
            $this->assertLessThanOrEqual($name - 40, 100 + ShareCard::width($word, StoryCover::wordSize($word)), $desk);
        }
        $this->assertSame(150, StoryCover::wordSize('Nigeria'), 'a word with room keeps its size');
    }

    public function test_every_desk_and_igbo_letters_are_drawn(): void
    {
        $seen = [];
        foreach (array_keys(StoryCover::DESKS) as $desk) {
            $bytes = StoryCover::png('Ndị Igbo na-eme ememme ọ̀hụrụ́ n’Enugu, Ọka na Ụmụahia: ₦5bn', $desk);
            $size = getimagesizefromstring($bytes);
            $this->assertSame([1600, 900], [$size[0], $size[1]]);
            $seen[] = md5($bytes);
        }
        $this->assertCount(count(StoryCover::DESKS), array_unique($seen));
        $this->assertSame(StoryCover::png(self::HEADLINE, 'nigeria'), StoryCover::png(self::HEADLINE, 'nigeria'));
        $this->assertNotEmpty(StoryCover::png(str_repeat('Wwwwwwwwww ', 10), 'world'));
    }
}
