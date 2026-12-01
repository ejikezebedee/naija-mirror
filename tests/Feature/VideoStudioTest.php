<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\Video;
use App\Services\Media\CaptionConverter;
use App\Services\Media\Ffmpeg;
use App\Services\Media\MalwareScanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Video studio (Stage 3C). Uses the real ffmpeg/ffprobe binaries (clips are generated per run); without them the
 * conversion tests are reported as skipped, not passed. The queue runs synchronously in tests, so the conversion
 * job runs during the upload request.
 */
class VideoStudioTest extends TestCase
{
    use RefreshDatabase;

    private static ?string $clip = null;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        config(['media.allow_unscanned' => true, 'media.clamav.enabled' => false, 'media.video_chunk_kb' => 64, 'media.video_queue' => 'sync']);
        $this->scanner('clean');
    }

    private function scanner(string $status): void
    {
        $this->app->instance(MalwareScanner::class, new class($status) implements MalwareScanner
        {
            public function __construct(private string $status) {}

            public function scan(string $absolutePath): array
            {
                return ['status' => $this->status, 'detail' => 'test scanner'];
            }
        });
    }

    /** A 2-second 1280x960 test clip with a tone and a recording location in its metadata (generated once per run). */
    private function clip(): string
    {
        $ffmpeg = new Process(['ffmpeg', '-version']);
        $ffmpeg->run();
        if (! $ffmpeg->isSuccessful()) {
            $this->markTestSkipped('ffmpeg is not installed on this machine.');
        }
        if (self::$clip === null || ! is_file(self::$clip)) {
            $path = sys_get_temp_dir().'/nm-clip-'.Str::random(8).'.mp4';
            $make = new Process(['ffmpeg', '-hide_banner', '-nostdin', '-y', '-f', 'lavfi', '-i', 'testsrc=size=1280x960:rate=25:duration=2',
                '-f', 'lavfi', '-i', 'sine=frequency=440:duration=2', '-shortest', '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-c:a', 'aac',
                '-metadata', 'location=+06.5244+003.3792/', '-metadata', 'title=Secret source interview', $path]);
            $make->setTimeout(120);
            $make->mustRun();
            self::$clip = $path;
        }

        return (string) file_get_contents(self::$clip);
    }

    private function sendParts(User $user, string $bytes, string $name, string $title = 'Flooding in Lekki'): TestResponse
    {
        $uploadId = (string) Str::uuid();
        $parts = str_split($bytes, 64 * 1024);
        $response = null;
        foreach ($parts as $index => $part) {
            $response = $this->signIn($user)->postJson('/admin/videos/chunk', [
                'upload_id' => $uploadId, 'index' => $index, 'total' => count($parts), 'size' => strlen($bytes), 'name' => $name, 'title' => $title,
                'chunk' => UploadedFile::fake()->createWithContent('part', $part),
            ]);
            if ($index < count($parts) - 1) {
                $response->assertOk()->assertJson(['received' => $index + 1]);
            }
        }

        return $response;
    }

    private function uploaded(User $user, string $title = 'Flooding in Lekki'): Video
    {
        $response = $this->sendParts($user, $this->clip(), 'lekki.mp4', $title)->assertOk();

        return Video::query()->findOrFail($response->json('id'));
    }

    public function test_upload_converts_to_web_mp4_with_poster_and_strips_metadata(): void
    {
        $editor = $this->staff(Role::Editor);
        $video = $this->uploaded($editor);

        $this->assertSame('ready', $video->status, (string) $video->error);
        $this->assertSame(2, $video->duration_seconds);
        $this->assertSame(720, $video->height, 'scaled down to 720 lines');
        $this->assertSame(960, $video->width);
        $this->assertNull($video->source_path);
        $this->assertSame([], Storage::disk('local')->allFiles('video-originals'), 'the original is removed after conversion');
        $this->assertSame([], Storage::disk('local')->allFiles('video-uploads'), 'upload parts are removed');
        $this->assertTrue(Storage::disk('public')->exists($video->path));
        $this->assertTrue(Storage::disk('public')->exists($video->poster_path));
        $this->assertStringStartsWith("\xFF\xD8", (string) Storage::disk('public')->get($video->poster_path), 'poster is a JPEG');

        $probe = new Process(['ffprobe', '-v', 'error', '-print_format', 'json', '-show_format', '-show_streams', Storage::disk('public')->path($video->path)]);
        $probe->mustRun();
        $info = json_decode($probe->getOutput(), true);
        $this->assertSame('h264', $info['streams'][0]['codec_name']);
        $this->assertContains('aac', array_column($info['streams'], 'codec_name'));
        $tags = json_encode($info['format']['tags'] ?? []);
        $this->assertStringNotContainsString('+06.5244', (string) $tags, 'recording location removed');
        $this->assertStringNotContainsString('Secret source', (string) $tags, 'embedded title removed');

        $this->assertTrue(AuditLog::query()->where('event', 'video.uploaded')->exists());
        $this->signIn($editor)->get('/admin/videos')->assertOk()->assertSee('Flooding in Lekki')->assertSee('needs captions');
    }

    public function test_files_that_are_not_suitable_videos_are_refused(): void
    {
        $editor = $this->staff(Role::Editor);
        $this->clip();

        // The wrong kind of file is refused at once.
        $png = imagecreatetruecolor(40, 40);
        ob_start();
        imagepng($png);
        $this->sendParts($editor, (string) ob_get_clean(), 'fake.mp4')->assertStatus(422)->assertJsonPath('errors.video_file.0', fn ($m) => str_contains($m, 'Only MP4, MOV and WebM'));
        $this->assertSame(0, Video::query()->count());

        // The checks on the video worker mark the video failed with the reason and delete the file.
        $cases = [
            'too long' => fn () => config(['media.max_video_seconds' => 1]),
            'malware scanner rejected' => fn () => $this->scanner('infected'),
            'could not be checked for malware' => function () {
                $this->scanner('unavailable');
                config(['media.allow_unscanned' => false]);
            },
        ];
        foreach ($cases as $reason => $setUp) {
            $setUp();
            $video = $this->uploaded($editor);
            $this->assertSame('failed', $video->status, $reason);
            $this->assertStringContainsString($reason, (string) $video->error);
            $this->assertNull($video->source_path);
            config(['media.max_video_seconds' => 3600, 'media.allow_unscanned' => true]);
            $this->scanner('clean');
        }
        $this->assertTrue(AuditLog::query()->where('event', 'video.rejected_malware')->exists());
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame([], Storage::disk('public')->allFiles());

        // Malformed part requests keep per-field errors.
        $this->signIn($editor)->postJson('/admin/videos/chunk', ['upload_id' => '../x', 'index' => 0, 'total' => 1, 'size' => 3, 'name' => 'a.mp4',
            'chunk' => UploadedFile::fake()->createWithContent('part', 'abc')])->assertStatus(422)->assertJsonValidationErrors('upload_id');
    }

    public function test_a_disguised_manifest_cannot_make_ffmpeg_open_other_files(): void
    {
        $this->clip();
        $editor = $this->staff(Role::Editor);
        // Sniffs as QuickTime, but FFmpeg's own guess would be a DASH manifest pointing at another file.
        $target = sys_get_temp_dir().'/nm-target-'.Str::random(6).'.mp4';
        copy((string) self::$clip, $target);
        $crafted = '<!--moovhdlrAAAAmhlrMPEG--><MPD xmlns="urn:mpeg:dash:schema:mpd:2011" profiles="urn:mpeg:dash:profile:isoff-live:2011" '
            .'type="static" mediaPresentationDuration="PT2S" minBufferTime="PT1S"><Period><AdaptationSet mimeType="video/mp4"><Representation id="1" '
            .'bandwidth="1000"><BaseURL>file://'.str_replace('\\', '/', $target).'</BaseURL></Representation></AdaptationSet></Period></MPD>';
        $this->assertSame('video/quicktime', (new \finfo(FILEINFO_MIME_TYPE))->buffer($crafted));

        $response = $this->sendParts($editor, $crafted, 'innocent.mov')->assertOk();
        $video = Video::query()->findOrFail($response->json('id'));
        $this->assertSame('failed', $video->status, 'the manifest is not read as a video');
        $this->assertStringContainsString('could not be read', (string) $video->error);
        $this->assertSame([], Storage::disk('public')->allFiles(), 'nothing from the other file was published');
        @unlink($target);
    }

    public function test_a_failed_conversion_keeps_the_original_for_another_try(): void
    {
        $editor = $this->staff(Role::Editor);
        config(['media.ffmpeg' => 'ffmpeg-binary-that-does-not-exist']);
        $video = $this->uploaded($editor);

        $this->assertSame('failed', $video->status);
        $this->assertStringContainsString('did not finish', (string) $video->error);
        $this->assertNotNull($video->source_path);
        $this->assertTrue(Storage::disk('local')->exists($video->source_path), 'the original is kept');
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame([], Storage::disk('local')->allFiles('video-work'));
        $this->signIn($editor)->get('/admin/videos/'.$video->id)->assertOk()->assertSee('did not finish')->assertSee('Try converting again');

        $author = $this->staff(Role::Author);
        $this->signIn($author)->post('/admin/videos/'.$video->id.'/retry')->assertForbidden();
        config(['media.ffmpeg' => 'ffmpeg']);
        $this->signIn($editor)->post('/admin/videos/'.$video->id.'/retry')->assertSessionHasNoErrors();
        $video->refresh();
        $this->assertSame('ready', $video->status);
        $this->assertNull($video->source_path);
        $this->signIn($editor)->post('/admin/videos/'.$video->id.'/retry')->assertSessionHasErrors('retry');
        $this->assertTrue(AuditLog::query()->where('event', 'video.retried')->exists());
    }

    public function test_a_repeated_last_part_does_not_create_a_second_video(): void
    {
        $editor = $this->staff(Role::Editor);
        $bytes = $this->clip();
        $uploadId = (string) Str::uuid();
        $parts = str_split($bytes, 64 * 1024);
        $send = fn (int $index) => $this->signIn($editor)->postJson('/admin/videos/chunk', ['upload_id' => $uploadId, 'index' => $index,
            'total' => count($parts), 'size' => strlen($bytes), 'name' => 'a.mp4', 'title' => 'Once',
            'chunk' => UploadedFile::fake()->createWithContent('part', $parts[$index])]);
        foreach (array_keys($parts) as $index) {
            $last = $send($index)->assertOk();
        }
        $again = $send(count($parts) - 1)->assertOk();
        $this->assertSame($last->json('id'), $again->json('id'));
        $this->assertSame(1, Video::query()->count());
    }

    public function test_captions_are_rebuilt_safely_from_srt_and_vtt(): void
    {
        $converter = new CaptionConverter;
        $srt = "1\r\n00:00:01,000 --> 00:00:02,500\r\n<script>alert(1)</script>Hello <b>Lagos</b> & <c.evil onclick=x>friends</c>\r\n\r\n"
            ."2\r\n00:00:03,000 --> 00:00:04,000 align:start position:10% evil:<x>\r\nSecond --> line\r\n";
        $vtt = $converter->toVtt($srt);
        $this->assertSame("WEBVTT\n\n00:00:01.000 --> 00:00:02.500\nalert(1)Hello <b>Lagos</b> &amp; friends\n\n00:00:03.000 --> 00:00:04.000 align:start position:10%\nSecond --&gt; line\n", $vtt);

        // Control characters cannot smuggle tags or a cue end past the cleaner.
        $this->assertSame("WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nc.xHi -- 00:00:09.000\n",
            $converter->toVtt("WEBVTT\n\n00:00:01.000 --> 00:00:02.000\n\x01c.x\x02Hi --\x02 00:00:09.000\n"));

        $styled = "WEBVTT\n\nSTYLE\n::cue { background: url(https://evil.example/x) }\n\nNOTE private remark\n\nintro\n00:01.000 --> 00:02.000\nHi\n";
        $this->assertSame("WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nHi\n", $converter->toVtt($styled));

        foreach (["WEBVTT\n\n00:00:05.000 --> 00:00:01.000\nBackwards\n", "just some text\n", "00:00:01.000 --> nonsense\nx\n"] as $bad) {
            try {
                $converter->toVtt($bad);
                $this->fail('accepted: '.$bad);
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('captions', $e->errors());
            }
        }
    }

    public function test_videos_reach_stories_only_when_converted_captioned_and_approved(): void
    {
        config(['newsroom.independent_approval' => true]);
        $author = $this->staff(Role::Author);
        $editor = $this->staff(Role::Editor);
        $video = $this->uploaded($author, 'Market <fire> "update"');
        $this->published($editor, null, ['slug' => 'market-fire', 'body_format' => 'markdown', 'body' => "Traders count losses.\n\n[video:".$video->id."]\n"]);
        $this->get('/news/market-fire')->assertOk()->assertDontSee('<video', false);

        // Approval needs captions (or "no speech"), and someone other than the uploader.
        $this->signIn($editor)->post('/admin/videos/'.$video->id.'/approve')->assertSessionHasErrors('approve');
        $this->signIn($author)->post('/admin/videos/'.$video->id.'/captions', ['language' => 'en',
            'captions' => UploadedFile::fake()->createWithContent('market.srt', "1\n00:00:00,500 --> 00:00:01,800\nThe fire started at dawn.\n")])->assertSessionHasNoErrors();
        $this->signIn($author)->post('/admin/videos/'.$video->id.'/approve')->assertForbidden();
        $this->signIn($editor)->post('/admin/videos/'.$video->id.'/approve')->assertSessionHasNoErrors();

        $html = $this->get('/news/market-fire')->assertOk()->getContent();
        $this->assertStringContainsString('<video controls preload="metadata" playsinline', $html);
        $this->assertStringContainsString('aria-label="Market &lt;fire&gt; &quot;update&quot;"', $html);
        $this->assertStringContainsString('<track kind="captions" src="'.route('video.captions', [$video->uuid, 'en']).'" srclang="en" label="English" default>', $html);
        $this->assertStringContainsString('<source src="'.Storage::disk('public')->url($video->fresh()->path).'" type="video/mp4">', $html);
        $this->assertStringNotContainsString('[video:', strip_tags($html));

        $track = $this->get(route('video.captions', [$video->uuid, 'en']));
        $track->assertOk()->assertHeader('Content-Type', 'text/vtt; charset=utf-8');
        $this->assertStringContainsString('The fire started at dawn.', $track->getContent());
        $this->get(route('video.captions', [$video->uuid, 'yo']))->assertNotFound();

        // Removing the only captions takes it out of stories; so does withdrawing approval.
        $caption = $video->captions()->firstOrFail();
        $this->signIn($author)->delete('/admin/videos/'.$video->id.'/captions/'.$caption->id)->assertForbidden();
        $this->signIn($editor)->delete('/admin/videos/'.$video->id.'/captions/'.$caption->id)->assertRedirect();
        $this->get('/news/market-fire')->assertDontSee('<video', false);
        $this->signIn($editor)->put('/admin/videos/'.$video->id, ['title' => 'Market fire', 'no_speech' => 1])->assertSessionHasNoErrors();
        $this->get('/news/market-fire')->assertSee('<video', false);
        $oldUuid = $video->fresh()->uuid;
        $oldPath = $video->fresh()->path;
        $this->signIn($editor)->post('/admin/videos/'.$video->id.'/withdraw');
        $this->get('/news/market-fire')->assertDontSee('<video', false);
        $video->refresh();
        $this->assertNotSame($oldUuid, $video->uuid, 'withdrawn videos move to a new address');
        $this->assertFalse(Storage::disk('public')->exists($oldPath));
        $this->assertTrue(Storage::disk('public')->exists($video->path));
        $this->assertTrue(Storage::disk('public')->exists($video->poster_path));

        // Captions of a video not cleared for stories: staff only, never cached.
        $this->signIn($editor)->post('/admin/videos/'.$video->id.'/captions', ['language' => 'en',
            'captions' => UploadedFile::fake()->createWithContent('again.vtt', "WEBVTT\n\n00:00.500 --> 00:01.500\nAgain\n")])->assertSessionHasNoErrors();
        $this->signIn($editor)->get(route('video.captions', [$video->uuid, 'en']))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        auth()->logout();
        $this->get(route('video.captions', [$video->uuid, 'en']))->assertNotFound();

        $events = AuditLog::query()->where('event', 'like', 'video.%')->orderBy('id')->pluck('event')->all();
        $this->assertSame(['video.uploaded', 'video.captions_added', 'video.approved', 'video.captions_removed', 'video.updated', 'video.withdrawn', 'video.captions_added'], $events);
    }

    public function test_permissions(): void
    {
        $author = $this->staff(Role::Author);
        $otherAuthor = $this->staff(Role::Correspondent);
        $analyst = $this->staff(Role::Analyst);
        $editor = $this->staff(Role::Editor);
        $video = $this->uploaded($author);

        $this->signIn($analyst)->get('/admin/videos')->assertForbidden();
        $this->signIn($analyst)->postJson('/admin/videos/chunk', [])->assertForbidden();
        $this->signIn($otherAuthor)->put('/admin/videos/'.$video->id, ['title' => 'Hijack'])->assertForbidden();
        $this->signIn($author)->put('/admin/videos/'.$video->id, ['title' => 'My own edit'])->assertSessionHasNoErrors();
        $this->signIn($author)->delete('/admin/videos/'.$video->id)->assertForbidden();

        // A caption belonging to another video cannot be removed through this one.
        $this->signIn($editor)->post('/admin/videos/'.$video->id.'/captions', ['language' => 'yo',
            'captions' => UploadedFile::fake()->createWithContent('a.vtt', "WEBVTT\n\n00:00.000 --> 00:01.000\nẸ káàbọ̀\n")])->assertSessionHasNoErrors();
        $other = $this->uploaded($editor);
        $caption = $video->captions()->firstOrFail();
        $this->signIn($editor)->delete('/admin/videos/'.$other->id.'/captions/'.$caption->id)->assertNotFound();

        // Deleting removes the files.
        $path = $video->fresh()->path;
        $this->signIn($editor)->delete('/admin/videos/'.$video->id)->assertRedirect('/admin/videos');
        $this->assertNull(Video::query()->find($video->id));
        $this->assertFalse(Storage::disk('public')->exists((string) $path));
        $this->assertSame([], Storage::disk('local')->allFiles('video-captions/'.$video->uuid));
    }

    public function test_ffprobe_ignores_audio_cover_art(): void
    {
        $this->clip();
        $mp3 = sys_get_temp_dir().'/nm-'.Str::random(6).'.mp3';
        (new Process(['ffmpeg', '-hide_banner', '-nostdin', '-y', '-f', 'lavfi', '-i', 'sine=duration=1', $mp3]))->mustRun();
        $this->assertNull((new Ffmpeg)->probe($mp3, 'mov'), 'audio is not a video');
        @unlink($mp3);
    }
}
