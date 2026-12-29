<?php

namespace Tests\Feature\Newsroom;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Media;
use App\Services\Media\MalwareScanner;
use App\Services\Media\MediaPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * POST /media: images only from Wikimedia Commons, licence read by the server.
 *
 * SIMULATION: the Commons API answers and the image download are Http::fake responses written for these tests (shaped
 * like the real imageinfo/extmetadata answer); the malware scanner is a test double. These tests show the server's
 * handling, not the live Commons API.
 */
class CommonsMediaTest extends TestCase
{
    use NewsroomApiHelpers;
    use RefreshDatabase;

    private const FILE_PAGE = 'https://commons.wikimedia.org/wiki/File:CBN_Headquarters_Abuja.jpg';

    private const FILE_URL = 'https://upload.wikimedia.org/wikipedia/commons/a/ab/CBN_Headquarters_Abuja.jpg';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNewsroom();
        Storage::fake('local');
        Storage::fake('public');
        $this->scanner('clean');
    }

    public function test_simulated_free_licence_image_is_imported_credited_and_approved_once(): void
    {
        $this->fakeCommons('CC BY-SA 4.0', '<a href="//commons.wikimedia.org/wiki/User:Example">Jane Example</a>');

        $response = $this->api('POST', '/media', ['file_url' => self::FILE_PAGE, 'alt' => 'The Central Bank of Nigeria headquarters in Abuja'], $this->researchSecret)
            ->assertCreated()->assertJsonPath('media.approved', true)->assertJsonPath('created', true);
        $media = Media::query()->findOrFail($response->json('media.id'));
        $this->assertSame('Photo: Jane Example, CC BY-SA 4.0, via Wikimedia Commons', $media->credit);
        $this->assertSame('CC BY-SA 4.0', $media->license);
        $this->assertSame(self::FILE_PAGE, $media->source_url);
        $this->assertSame($this->desk->id, $media->uploaded_by);
        $this->assertSame(Media::APPROVED, $media->status);
        $this->assertTrue(AuditLog::query()->where('event', 'newsroom.media_imported')->exists());

        // The same file again (another key) returns the same image: idempotent by sha256.
        $again = $this->api('POST', '/media', ['file_url' => self::FILE_PAGE, 'alt' => 'The Central Bank of Nigeria headquarters in Abuja'], $this->researchSecret)
            ->assertOk()->assertJsonPath('created', false);
        $this->assertSame($media->id, $again->json('media.id'));
        $this->assertSame(1, Media::query()->count());
    }

    /**
     * Simulated (Http::fake): a photo wider than download_width (here a 9000-pixel, 60 MB original, over the library's
     * pixel and byte limits) is taken as the copy Commons scales to that width, so the story keeps its cover. The
     * original is never downloaded. Found in the local end-to-end trial (two covers lost to "over 40 megapixels").
     */
    public function test_simulated_a_very_large_photo_is_taken_as_the_scaled_copy_commons_offers(): void
    {
        // The form Commons really answers (checked 2026-12-11): scaled copies come from thumb.wikimedia.org, in a width bucket.
        $thumb = 'https://thumb.wikimedia.org/wikipedia/commons/thumb/a/ab/CBN_Headquarters_Abuja.jpg/3840px-CBN_Headquarters_Abuja.jpg?utm_source=commons.wikimedia.org&utm_campaign=imageinfo&utm_content=thumbnail';
        $this->infoExtra = ['width' => 9000, 'height' => 6000, 'size' => 60_000_000, 'thumburl' => $thumb, 'thumbwidth' => 2400, 'thumbheight' => 1600];
        $this->fakeCommons('CC BY-SA 4.0', 'Jane Example');

        $this->api('POST', '/media', ['file_url' => self::FILE_PAGE, 'alt' => 'The Central Bank of Nigeria headquarters in Abuja'], $this->researchSecret)
            ->assertCreated()->assertJsonPath('media.approved', true);
        Http::assertSent(fn ($request) => $request->url() === $thumb);
        Http::assertNotSent(fn ($request) => $request->url() === self::FILE_URL);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'iiurlwidth=2400'));
    }

    /**
     * Simulated (Http::fake), reproducing the bug behind seven lost covers (runs of 2026-12-11 and 2026-12-12): a photo
     * between download_width and Commons' 3840-pixel bucket (here 3000 pixels, a common camera width) is not scaled up by
     * Commons, which answers with the original on upload.wikimedia.org as thumburl ("thumbnail_unscaled", the form the
     * live API gave on 2026-12-12). The importer used to refuse it ("Commons did not give a file address on
     * thumb.wikimedia.org"); it now takes the original from upload.wikimedia.org, under the byte limit.
     */
    public function test_simulated_a_photo_commons_does_not_scale_up_is_taken_as_the_original(): void
    {
        $unscaled = self::FILE_URL.'?utm_source=commons.wikimedia.org&utm_campaign=imageinfo&utm_content=thumbnail_unscaled';
        $this->infoExtra = ['width' => 3000, 'height' => 2000, 'size' => 4_500_000, 'thumburl' => $unscaled, 'thumbwidth' => 3000, 'thumbheight' => 2000];
        $this->fakeCommons('CC BY-SA 4.0', 'Jane Example');

        $this->api('POST', '/media', ['file_url' => self::FILE_PAGE, 'alt' => 'The Central Bank of Nigeria headquarters in Abuja'], $this->researchSecret)
            ->assertCreated()->assertJsonPath('media.approved', true);
        Http::assertSent(fn ($request) => $request->url() === self::FILE_URL);
        Http::assertNotSent(fn ($request) => str_starts_with($request->url(), 'https://thumb.wikimedia.org/'));
    }

    /** Simulated: the unscaled original still meets the byte limit, and a thumburl on any other host is refused. */
    public function test_simulated_unscaled_originals_keep_the_byte_limit_and_other_hosts_are_refused(): void
    {
        $alt = 'The Central Bank of Nigeria headquarters in Abuja';
        $this->infoExtra = ['width' => 3600, 'height' => 2400, 'size' => 30_000_000, 'thumburl' => self::FILE_URL];
        $this->fakeCommons('CC BY-SA 4.0', 'Jane Example');
        $this->api('POST', '/media', ['file_url' => self::FILE_PAGE, 'alt' => $alt], $this->researchSecret)
            ->assertStatus(422)->assertJsonPath('error.message', 'The original file is larger than 25 MB.');

        $this->infoExtra = ['width' => 5000, 'height' => 3000, 'size' => 9_000_000, 'thumburl' => 'https://images.example.org/CBN.jpg'];
        $this->api('POST', '/media', ['file_url' => self::FILE_PAGE, 'alt' => $alt], $this->researchSecret)
            ->assertStatus(422)->assertJsonPath('error.message', 'Commons did not give a file address on thumb.wikimedia.org or upload.wikimedia.org.');
        Http::assertNotSent(fn ($request) => in_array(parse_url($request->url(), PHP_URL_HOST), ['images.example.org', 'upload.wikimedia.org'], true));
        $this->assertSame(0, Media::query()->count());
    }

    public function test_simulated_an_image_an_editor_rejected_is_not_imported_again(): void
    {
        $this->fakeCommons('CC BY-SA 4.0', 'Jane Example');
        $id = $this->api('POST', '/media', ['file_url' => self::FILE_PAGE, 'alt' => 'The Central Bank of Nigeria headquarters in Abuja'], $this->researchSecret)
            ->assertCreated()->json('media.id');
        app(MediaPublisher::class)->reject(Media::query()->findOrFail($id), $this->staff(Role::Editor), 'Not the CBN building.');

        // The same Commons file, however its address is written: refused before any network call.
        $calls = count(Http::recorded());
        foreach ([self::FILE_PAGE, 'https://commons.m.wikimedia.org/wiki/File:CBN%20Headquarters_Abuja.jpg', 'https://commons.wikimedia.org/wiki/File:cBN_Headquarters_Abuja.jpg'] as $page) {
            $this->api('POST', '/media', ['file_url' => $page, 'alt' => 'The Central Bank of Nigeria headquarters in Abuja'], $this->researchSecret)
                ->assertStatus(409)->assertJsonPath('error.code', 'previously_rejected');
        }
        $this->assertSame($calls, count(Http::recorded()));

        // The same file under another title: refused by its sha256 after the download.
        $this->api('POST', '/media', ['file_url' => 'https://commons.wikimedia.org/wiki/File:Another_name.jpg', 'alt' => 'The Central Bank of Nigeria headquarters'], $this->researchSecret)
            ->assertStatus(409)->assertJsonPath('error.code', 'previously_rejected');
        $this->assertSame(1, Media::query()->count());
        $this->assertSame(4, AuditLog::query()->where('event', 'newsroom.media_refused')->get()->filter(fn ($log) => ($log->context['reason'] ?? null) === 'previously_rejected')->count());
    }

    public function test_simulated_long_credit_and_licence_are_cut_to_the_columns(): void
    {
        $this->fakeCommons('PD-'.str_repeat('ü', 250), str_repeat('Ọlá ', 80));
        $id = $this->api('POST', '/media', ['file_url' => self::FILE_PAGE, 'alt' => str_repeat('é', 300)], $this->researchSecret)->assertCreated()->json('media.id');
        $media = Media::query()->findOrFail($id);
        foreach (['credit' => 200, 'license' => 200, 'alt' => 300] as $field => $max) {
            $value = (string) $media->{$field};
            $this->assertLessThanOrEqual($max, mb_strlen($value), $field);
            $this->assertTrue(mb_check_encoding($value, 'UTF-8'), $field);
        }
        $this->assertStringStartsWith('Photo: Ọlá Ọlá', (string) $media->credit);
        $this->assertStringEndsWith('via Wikimedia Commons', (string) $media->credit);
    }

    public function test_simulated_non_free_or_unknown_licences_are_refused(): void
    {
        foreach (['CC BY-NC 4.0', 'CC BY-ND 2.0', 'CC BY-NC-SA 3.0', '', 'All rights reserved'] as $licence) {
            $this->fakeCommons($licence, 'Jane Example');
            $this->api('POST', '/media', ['file_url' => self::FILE_PAGE, 'alt' => 'The Central Bank of Nigeria headquarters'], $this->researchSecret)
                ->assertStatus(422)->assertJsonPath('error.code', 'licence')
                ->assertJsonPath('error.message', fn (string $m) => str_contains($m, $licence === '' ? 'unknown' : $licence));
        }
        $this->assertSame(0, Media::query()->count());
        $this->assertSame(5, AuditLog::query()->where('event', 'newsroom.media_refused')->count());
        Http::assertNotSent(fn ($request) => str_starts_with($request->url(), 'https://upload.wikimedia.org/'));
    }

    public function test_simulated_commons_api_failures_and_bad_addresses(): void
    {
        // Http::fake keeps the first matching stub, so one stub answers differently per call: first an outage, then "missing".
        $answers = [
            fn () => Http::response('Server error', 503, ['Content-Type' => 'text/html']),
            fn () => Http::response(['query' => ['pages' => [['title' => 'File:Nope.jpg', 'missing' => true]]]], 200),
        ];
        Http::fake(['https://commons.wikimedia.org/*' => function () use (&$answers) {
            return count($answers) > 1 ? array_shift($answers)() : $answers[0]();
        }]);
        $this->api('POST', '/media', ['file_url' => self::FILE_PAGE, 'alt' => 'The Central Bank of Nigeria'], $this->researchSecret)
            ->assertStatus(502)->assertJsonPath('error.code', 'commons_unavailable');

        $this->api('POST', '/media', ['file_url' => 'https://commons.wikimedia.org/wiki/File:Nope.jpg', 'alt' => 'Nothing here at all'], $this->researchSecret)
            ->assertStatus(422)->assertJsonPath('error.message', 'That file does not exist on Wikimedia Commons.');

        foreach (['https://example.com/wiki/File:X.jpg', 'https://upload.wikimedia.org/wikipedia/commons/a/ab/X.jpg', 'http://commons.wikimedia.org/wiki/File:X.jpg'] as $url) {
            $this->api('POST', '/media', ['file_url' => $url, 'alt' => 'Some alt text'], $this->researchSecret)->assertStatus(422)->assertJsonPath('error.code', 'refused');
        }
        $this->api('POST', '/media', ['file_url' => self::FILE_PAGE], $this->researchSecret)->assertStatus(422)->assertJsonValidationErrors('alt');
        $this->assertSame(0, Media::query()->count());
    }

    public function test_simulated_image_without_a_clean_scan_stays_unapproved(): void
    {
        $this->scanner('unavailable');
        config(['media.allow_unscanned' => false]); // as in production
        $this->fakeCommons('CC0', 'Jane Example');
        $this->api('POST', '/media', ['file_url' => self::FILE_PAGE, 'alt' => 'The Central Bank of Nigeria headquarters'], $this->researchSecret)
            ->assertCreated()->assertJsonPath('media.approved', false)->assertJsonPath('media.status', Media::STAGING);
    }

    public function test_simulated_every_mediawiki_spelling_of_a_rejected_title_is_refused_before_any_network_call(): void
    {
        $this->fakeCommons('CC BY-SA 4.0', 'Jane Example');
        $id = $this->api('POST', '/media', ['file_url' => self::FILE_PAGE, 'alt' => 'The Central Bank of Nigeria headquarters in Abuja'], $this->researchSecret)
            ->assertCreated()->json('media.id');
        app(MediaPublisher::class)->reject(Media::query()->findOrFail($id), $this->staff(Role::Editor), 'Not the CBN building.');

        // MediaWiki reads runs of spaces, underscores and no-break spaces as one space, and drops them after "File:".
        $calls = count(Http::recorded());
        foreach (['File:CBN__Headquarters_Abuja.jpg', 'File:_CBN_Headquarters_Abuja.jpg', 'File:CBN%C2%A0Headquarters_Abuja.jpg',
            'File:CBN%20_%20Headquarters%5FAbuja.jpg', 'File:%E2%80%83cBN_Headquarters_Abuja.jpg_'] as $spelling) {
            $this->api('POST', '/media', ['file_url' => 'https://commons.wikimedia.org/wiki/'.$spelling, 'alt' => 'The Central Bank of Nigeria headquarters in Abuja'], $this->researchSecret)
                ->assertStatus(409)->assertJsonPath('error.code', 'previously_rejected');
        }
        $this->assertSame($calls, count(Http::recorded()), 'refused before any network call');
    }

    public function test_simulated_the_canonical_title_commons_answers_is_checked_against_rejections(): void
    {
        $this->fakeCommons('CC BY-SA 4.0', 'Jane Example');
        $id = $this->api('POST', '/media', ['file_url' => self::FILE_PAGE, 'alt' => 'The Central Bank of Nigeria headquarters in Abuja'], $this->researchSecret)
            ->assertCreated()->json('media.id');
        app(MediaPublisher::class)->reject(Media::query()->findOrFail($id), $this->staff(Role::Editor), 'Not the CBN building.');

        // Commons resolves another spelling to the rejected file page, and the file has a new upload version (new bytes,
        // so the sha256 check cannot match).
        $this->canonical = 'File:CBN Headquarters Abuja.jpg';
        $this->variant = 1;
        $downloads = fn () => Http::recorded(fn ($request) => str_starts_with($request->url(), 'https://upload.wikimedia.org/'))->count();
        $before = $downloads();
        $this->api('POST', '/media', ['file_url' => 'https://commons.wikimedia.org/wiki/File:CBN_HQ_Abuja.jpg', 'alt' => 'The Central Bank of Nigeria headquarters in Abuja'], $this->researchSecret)
            ->assertStatus(409)->assertJsonPath('error.code', 'previously_rejected');
        $this->assertSame($before, $downloads(), 'refused before the download');
        $this->assertSame(1, Media::query()->count());
    }

    public function test_simulated_an_image_left_unapproved_by_a_scan_outage_is_scanned_again_and_approved(): void
    {
        config(['media.allow_unscanned' => false]); // as in production
        $this->scanner('error'); // clamd unreachable during the first import
        $this->fakeCommons('CC0', 'Jane Example');
        $id = $this->api('POST', '/media', ['file_url' => self::FILE_PAGE, 'alt' => 'The Central Bank of Nigeria headquarters'], $this->researchSecret)
            ->assertCreated()->assertJsonPath('media.approved', false)->json('media.id');

        // Still down: stays in staging, honestly reported.
        $this->api('POST', '/media', ['file_url' => self::FILE_PAGE, 'alt' => 'The Central Bank of Nigeria headquarters'], $this->researchSecret)
            ->assertOk()->assertJsonPath('created', false)->assertJsonPath('media.approved', false)->assertJsonPath('media.scan_status', 'error');

        // The scanner is back: the same file is scanned again and approved.
        $this->scanner('clean');
        $this->api('POST', '/media', ['file_url' => self::FILE_PAGE, 'alt' => 'The Central Bank of Nigeria headquarters'], $this->researchSecret)
            ->assertOk()->assertJsonPath('created', false)->assertJsonPath('media.id', $id)->assertJsonPath('media.approved', true)->assertJsonPath('media.scan_status', 'clean');
        $this->assertSame(Media::APPROVED, Media::query()->findOrFail($id)->status);
        $this->assertSame(2, AuditLog::query()->where('event', 'media.rescanned')->count());
        $this->assertSame(1, Media::query()->count());

        // An approved image is not scanned again.
        $this->scanner('infected');
        $this->api('POST', '/media', ['file_url' => self::FILE_PAGE, 'alt' => 'The Central Bank of Nigeria headquarters'], $this->researchSecret)
            ->assertOk()->assertJsonPath('media.approved', true);
        $this->assertSame(2, AuditLog::query()->where('event', 'media.rescanned')->count());
    }

    /**
     * R2-37: the caption and alt text are shown to readers with the photo. They are plain text and quote no one; the
     * caption states no figure but the year the photo was taken. Checked before any network call; a refusal costs the
     * story its photo only.
     */
    public function test_simulated_caption_and_alt_text_are_checked_before_any_import(): void
    {
        $this->fakeCommons('CC BY-SA 4.0', 'Jane Example');
        $alt = 'The Central Bank of Nigeria headquarters in Abuja';
        foreach ([
            ['caption' => 'Police said 300 protesters were shot at this spot', 'why' => 'no figure or quantity'],
            ['caption' => 'File photo: many protesters gathered here', 'why' => 'no figure or quantity'],
            ['caption' => '"We stole it," the minister said', 'why' => 'may not quote anyone'],
            ['caption' => 'File photo: see https://example.org/x', 'why' => 'web address'],
            ['caption' => 'File photo: [the bank](/about)', 'why' => 'Markdown link'],
            ['alt' => 'The <b>bank</b> headquarters in Abuja', 'why' => 'HTML markup'],
            ['alt' => 'A banner reading "Release the funds now" at the gate', 'why' => 'may not quote anyone'],
        ] as $case) {
            $this->api('POST', '/media', ['file_url' => self::FILE_PAGE, 'alt' => $case['alt'] ?? $alt] + (isset($case['caption']) ? ['caption' => $case['caption']] : []), $this->researchSecret)
                ->assertStatus(422)->assertJsonPath('error.code', 'text_refused')->assertJsonPath('error.message', fn (string $m) => str_contains($m, $case['why']));
        }
        $this->assertSame(0, count(Http::recorded()));
        $this->assertSame(0, Media::query()->count());

        // A caption that describes the photo, with the year it was taken, and an alt text that counts what it shows.
        foreach (['File photo: the CBN headquarters in Abuja, 2019', 'File photo (2019)', 'Taken in 2021 at the bank\'s gate'] as $i => $caption) {
            $this->variant = $i;
            $this->api('POST', '/media', ['file_url' => self::FILE_PAGE, 'alt' => 'Two men walk past the Central Bank of Nigeria headquarters', 'caption' => $caption], $this->researchSecret)
                ->assertCreated();
        }
        $this->assertSame(3, Media::query()->count());
    }

    /**
     * R2-37: the same photo asked for again with another caption or alt text. The image's text is what readers see with
     * every story that shows it, so it takes the new text while nothing uses the image; once a story or an open package does,
     * the photo comes back with the words it has, and the answer says so (texts_kept), so nothing is kept in silence.
     */
    public function test_simulated_a_reused_photo_never_keeps_another_storys_caption(): void
    {
        $this->fakeCommons('CC BY-SA 4.0', 'Jane Example');
        $first = ['file_url' => self::FILE_PAGE, 'alt' => 'The Central Bank of Nigeria headquarters in Abuja', 'caption' => 'File photo: the CBN headquarters in Abuja'];
        $id = $this->api('POST', '/media', $first, $this->researchSecret)->assertCreated()->json('media.id');

        // Not used by any story, and its text was set more than a day ago (no run still preparing a story with it): the
        // new text replaces the old one.
        $this->travel(25)->hours();
        $second = ['alt' => 'The front of the Central Bank of Nigeria building', 'caption' => 'File photo: the Central Bank building in Abuja, 2020'] + $first;
        $this->api('POST', '/media', $second, $this->researchSecret)->assertOk()->assertJsonPath('media.id', $id)->assertJsonPath('media.alt', $second['alt']);
        $media = Media::query()->findOrFail($id);
        $this->assertSame([$second['alt'], $second['caption']], [$media->alt, $media->caption]);
        $this->assertTrue(AuditLog::query()->where('event', 'newsroom.media_retexted')->exists());

        // A story shows it: other text is refused, and the story's caption stays; the same text is still fine.
        $story = $this->published($this->desk, null, ['lead_media_id' => $id]);
        $this->api('POST', '/media', ['caption' => 'File photo: a protest at the bank'] + $second, $this->researchSecret)
            ->assertOk()->assertJsonPath('texts_kept', true)->assertJsonPath('media.id', $id)->assertJsonPath('media.caption', $second['caption']);
        $this->get($story->url())->assertOk()->assertSee($second['caption']);
        $this->assertSame($second['caption'], Media::query()->findOrFail($id)->caption);
        $this->api('POST', '/media', $second, $this->researchSecret)->assertOk()->assertJsonPath('media.id', $id);

        // A caption dropped is other text too.
        $this->api('POST', '/media', array_diff_key($second, ['caption' => true]), $this->researchSecret)->assertOk()->assertJsonPath('texts_kept', true)->assertJsonPath('media.caption', $second['caption']);
    }

    /**
     * R2-37 follow-up: the runner imports the photos of every story of a run before it submits any of them, so the server
     * sees no open package yet. Story B asking for story A's photo with other text in the same run gets it with A's words
     * instead of changing A's caption under it; A's text stays, and A submitted then records its own text.
     */
    public function test_simulated_a_photo_given_text_within_the_last_day_keeps_it_for_the_story_being_prepared(): void
    {
        $this->fakeCommons('CC BY-SA 4.0', 'Jane Example');
        $storyA = ['file_url' => self::FILE_PAGE, 'alt' => 'President Tinubu at a podium', 'caption' => 'File photo: President Tinubu at the ECOWAS summit in Abuja'];
        $id = $this->api('POST', '/media', $storyA, $this->researchSecret)->assertCreated()->json('media.id');

        $this->travel(3)->hours();
        $storyB = ['alt' => 'President Tinubu waving to a crowd', 'caption' => 'File photo: President Tinubu in Kano'] + $storyA;
        $this->api('POST', '/media', $storyB, $this->researchSecret)
            ->assertOk()->assertJsonPath('texts_kept', true)->assertJsonPath('media.alt', $storyA['alt']);
        $media = Media::query()->findOrFail($id);
        $this->assertSame([$storyA['alt'], $storyA['caption']], [$media->alt, $media->caption]);
        $this->assertFalse(AuditLog::query()->where('event', 'newsroom.media_retexted')->exists());
        // Story A asking again with its own text is still fine.
        $this->api('POST', '/media', $storyA, $this->researchSecret)->assertOk()->assertJsonPath('media.id', $id);
    }

    private ?string $canonical = null;

    private int $variant = 0;

    private string $licence = '';

    private string $artist = '';

    private bool $faked = false;

    /** @var array<string, mixed> extra imageinfo fields a test sets (e.g. width and thumburl) */
    private array $infoExtra = [];

    /** Http::fake keeps the first matching stub, so the stub is registered once and reads the current licence and artist. */
    private function fakeCommons(string $licence, string $artist): void
    {
        [$this->licence, $this->artist] = [$licence, $artist];
        if ($this->faked) {
            return;
        }
        $this->faked = true;
        Http::fake([
            'https://commons.wikimedia.org/*' => fn ($request) => Http::response(['query' => ['pages' => [[
                // The title Commons answers: the one asked for (as MediaWiki normalises it), unless a test sets another.
                'title' => $this->canonical ?? $this->askedTitle($request->url()),
                // A test's extra fields win over these defaults (size included).
                'imageinfo' => [array_replace([
                    'url' => self::FILE_URL, 'size' => 40000, 'mime' => 'image/jpeg',
                    'extmetadata' => ['LicenseShortName' => ['value' => $this->licence], 'Artist' => ['value' => $this->artist], 'ImageDescription' => ['value' => 'Building']],
                ], $this->infoExtra)],
            ]]]], 200, ['Content-Type' => 'application/json; charset=utf-8']),
            'https://upload.wikimedia.org/*' => fn () => Http::response($this->jpeg(), 200, ['Content-Type' => 'image/jpeg']),
            'https://thumb.wikimedia.org/*' => fn () => Http::response($this->jpeg(), 200, ['Content-Type' => 'image/jpeg']),
        ]);
    }

    private function askedTitle(string $url): string
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return str_replace('_', ' ', (string) ($query['titles'] ?? 'File:CBN Headquarters Abuja.jpg'));
    }

    private function jpeg(): string
    {
        $image = imagecreatetruecolor(640, 400);
        imagefill($image, 0, 0, imagecolorallocate($image, 20, 120 + $this->variant * 40, 60));
        ob_start();
        imagejpeg($image, null, 80);

        return (string) ob_get_clean();
    }

    private function scanner(string $status): void
    {
        $this->app->instance(MalwareScanner::class, new class($status) implements MalwareScanner
        {
            public function __construct(private string $status) {}

            public function scan(string $absolutePath): array
            {
                return ['status' => $this->status, 'detail' => 'test double'];
            }
        });
    }
}
