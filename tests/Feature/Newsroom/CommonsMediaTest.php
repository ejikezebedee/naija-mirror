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

    private string $licence = '';

    private string $artist = '';

    private bool $faked = false;

    /** Http::fake keeps the first matching stub, so the stub is registered once and reads the current licence and artist. */
    private function fakeCommons(string $licence, string $artist): void
    {
        [$this->licence, $this->artist] = [$licence, $artist];
        if ($this->faked) {
            return;
        }
        $this->faked = true;
        Http::fake([
            'https://commons.wikimedia.org/*' => fn () => Http::response(['query' => ['pages' => [[
                'title' => 'File:CBN Headquarters Abuja.jpg',
                'imageinfo' => [[
                    'url' => self::FILE_URL, 'size' => 40000, 'mime' => 'image/jpeg',
                    'extmetadata' => ['LicenseShortName' => ['value' => $this->licence], 'Artist' => ['value' => $this->artist], 'ImageDescription' => ['value' => 'Building']],
                ]],
            ]]]], 200, ['Content-Type' => 'application/json; charset=utf-8']),
            'https://upload.wikimedia.org/*' => fn () => Http::response($this->jpeg(), 200, ['Content-Type' => 'image/jpeg']),
        ]);
    }

    private function jpeg(): string
    {
        $image = imagecreatetruecolor(640, 400);
        imagefill($image, 0, 0, imagecolorallocate($image, 20, 120, 60));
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
