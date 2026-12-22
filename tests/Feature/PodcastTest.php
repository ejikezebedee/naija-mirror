<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Article;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Media;
use App\Models\PodcastAudio;
use App\Models\Setting;
use App\Models\User;
use App\Services\Media\MalwareScanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\TestCase;

/**
 * Podcast section (owner request 2026-12-01): episodes are articles of kind "podcast" with an uploaded audio file,
 * published from the same one-page form ("Publish now"), listed on /podcast, played inline, and offered to podcast
 * apps through /podcast/feed.xml. All tests go through the real forms and public URLs.
 */
class PodcastTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        config(['media.allow_unscanned' => true, 'media.clamav.enabled' => false, 'newsroom.independent_approval' => false]);
    }

    /** A fresh copy of a committed fixture, as a browser would upload it. */
    private function upload(string $fixture, ?string $clientName = null, ?string $clientMime = null): UploadedFile
    {
        $source = base_path('tests/fixtures/audio/'.$fixture);
        $path = tempnam(sys_get_temp_dir(), 'nm').'-'.$fixture;
        copy($source, $path);

        return new UploadedFile($path, $clientName ?? $fixture, $clientMime ?? 'audio/mpeg', null, true);
    }

    private function fileWith(string $bytes, string $name, string $mime): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'nm').'-'.$name;
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $name, $mime, null, true);
    }

    private function png(): string
    {
        $img = imagecreatetruecolor(400, 300);
        imagefill($img, 0, 0, imagecolorallocate($img, 10, 120, 60));
        ob_start();
        imagepng($img);

        return (string) ob_get_clean();
    }

    private function photo(): UploadedFile
    {
        $img = imagecreatetruecolor(1000, 600);
        imagefill($img, 0, 0, imagecolorallocate($img, 40, 80, 120));
        $path = tempnam(sys_get_temp_dir(), 'nm').'.jpg';
        imagejpeg($img, $path, 90);

        return new UploadedFile($path, 'cover.jpg', 'image/jpeg', null, true);
    }

    private function podcastCategory(): Category
    {
        return Category::query()->where('slug', 'podcast')->firstOrFail();
    }

    /** What the "New podcast episode" form sends; the button decides the status. */
    private function form(array $extra = []): array
    {
        return $extra + [
            'title' => 'Lagos traffic, explained', 'excerpt' => 'Why the city moves so slowly, and what could change.',
            'body' => "In this episode we talk to two transport planners.\n\n## Guests\n\n- A planner\n- A commuter",
            'body_format' => 'markdown', 'sources' => '', 'category_id' => (string) $this->podcastCategory()->id, 'kind' => 'podcast',
            'sponsor' => '', 'status' => 'draft', 'publish_at' => '', 'embargo_until' => '', 'illustration' => '', 'tags' => '',
            'indexable' => '1', 'lead_media_id' => '', 'video_url' => '', 'seo_title' => '', 'seo_description' => '',
            'cover_alt' => '', 'cover_caption' => '', 'cover_credit' => 'The Naija Mirror', 'cover_license' => 'Own photo',
            'audio_id' => '', 'episode_number' => '', 'season_number' => '',
        ];
    }

    private function scannerSays(string $status): void
    {
        $this->app->instance(MalwareScanner::class, new class($status) implements MalwareScanner
        {
            public function __construct(private string $status) {}

            public function scan(string $absolutePath): array
            {
                return ['status' => $this->status, 'detail' => $this->status === 'infected' ? 'Eicar-Test-Signature FOUND' : 'test scanner'];
            }
        });
    }

    /** Publish an episode through the form and return it. */
    private function publishEpisode(User $owner, array $extra = [], string $fixture = 'tone-3s.mp3'): Article
    {
        $this->signIn($owner)->post('/admin/articles', $this->form($extra + ['publish_action' => 'publish', 'audio_file' => $this->upload($fixture)]))
            ->assertSessionHasNoErrors();

        return Article::query()->latest('id')->firstOrFail();
    }

    // ---- Migration and navigation ----------------------------------------------------------------------

    public function test_the_migration_adds_a_top_level_podcast_section_shown_in_the_navigation(): void
    {
        $category = $this->podcastCategory();
        $this->assertNull($category->parent_id);
        $this->assertSame('Podcast', $category->name);
        $this->assertSame(route('podcast'), $category->url());

        // In the navigation from the first published episode on (App\Support\PodcastMenu).
        $this->get('/about')->assertOk()->assertDontSee('<a href="'.route('podcast').'"', false);
        $this->publishEpisode($this->staff(Role::Owner));
        $this->get('/about')->assertOk()->assertSee('<a href="'.route('podcast').'"', false);
        $this->get('/sections/podcast')->assertRedirect(route('podcast'));
    }

    public function test_the_migration_rolls_back_and_keeps_a_section_that_has_articles(): void
    {
        $migration = require database_path('migrations/2026_12_04_000100_podcast.php');

        $migration->down();
        $this->assertFalse(Category::query()->where('slug', 'podcast')->exists());
        $this->assertFalse(Schema::hasTable('podcast_audios'));
        $this->assertFalse(Schema::hasColumn('articles', 'audio_id'));

        $migration->up();
        $this->assertTrue(Category::query()->where('slug', 'podcast')->exists());
        $this->assertTrue(Schema::hasColumn('articles', 'explicit'));

        // An article in the section keeps the section on rollback (existing content is never orphaned).
        $this->article($this->staff(Role::Owner), $this->podcastCategory(), ['kind' => 'news']);
        $migration->down();
        $this->assertTrue(Category::query()->where('slug', 'podcast')->exists());
        $migration->up();
        $this->assertSame(1, Category::query()->where('slug', 'podcast')->count());
    }

    // ---- One-page publishing ----------------------------------------------------------------------------

    public function test_the_new_podcast_episode_form_preselects_the_type_and_section(): void
    {
        $this->signIn($this->staff(Role::Owner))->get('/admin/articles/create?kind=podcast')->assertOk()
            ->assertSee('New podcast episode')
            ->assertSee('<option value="podcast" selected', false)
            ->assertSee('<option value="'.$this->podcastCategory()->id.'" selected', false)
            ->assertSee('name="audio_file"', false)
            ->assertSee('MP3 or M4A, up to 300 MB')
            ->assertSee('name="publish_action" value="publish"', false);
    }

    public function test_upload_mp3_and_publish_in_one_submit(): void
    {
        $owner = $this->staff(Role::Owner);

        $this->signIn($owner)->post('/admin/articles', $this->form([
            'publish_action' => 'publish', 'audio_file' => $this->upload('tone-3s.mp3', 'Episode 1 – Lagos traffic.mp3'),
            'episode_number' => '1', 'season_number' => '2', 'explicit' => '1',
        ]))->assertSessionHasNoErrors()->assertSessionHas('message', 'Published. The article is live on the site now.');

        $article = Article::query()->firstOrFail();
        $audio = PodcastAudio::query()->firstOrFail();
        $this->assertSame('published', $article->status->value);
        $this->assertSame('podcast', $article->kind->value);
        $this->assertSame($audio->id, $article->audio_id);
        $this->assertSame(1, $article->episode_number);
        $this->assertSame(2, $article->season_number);
        $this->assertTrue($article->explicit);
        $this->assertSame('audio/mpeg', $audio->mime);
        $this->assertSame(3, $audio->duration_seconds);
        $this->assertSame(hash_file('sha256', base_path('tests/fixtures/audio/tone-3s.mp3')), $audio->sha256);
        // No ClamAV in tests (MEDIA_ALLOW_UNSCANNED is on here); the stored status says so honestly.
        $this->assertSame('unavailable', $audio->scan_status);
        $this->assertStringStartsWith('podcast/'.$audio->uuid.'/episode-1-lagos-traffic.mp3', $audio->path);
        Storage::disk('public')->assertExists($audio->path);
        $this->assertTrue(AuditLog::query()->where('event', 'podcast_audio.uploaded')->exists());
    }

    public function test_m4a_is_accepted(): void
    {
        $article = $this->publishEpisode($this->staff(Role::Owner), [], 'tone-3s.m4a');

        $audio = $article->audio;
        $this->assertSame('audio/mp4', $audio->mime);
        $this->assertStringEndsWith('.m4a', $audio->path);
        $this->assertSame(3, $audio->duration_seconds);
    }

    public function test_an_image_renamed_to_mp3_is_refused_with_a_plain_message(): void
    {
        $this->signIn($this->staff(Role::Owner))->post('/admin/articles', $this->form([
            'publish_action' => 'publish', 'audio_file' => $this->fileWith($this->png(), 'episode.mp3', 'audio/mpeg'),
        ]))->assertSessionHasErrors(['audio_file' => 'Only MP3 and M4A audio files are accepted, and this file is not one (it looks like an image). Export the episode as an MP3 file and upload that.']);

        $this->assertSame(0, PodcastAudio::query()->count());
        $this->assertSame(0, Article::query()->count());
    }

    public function test_a_text_file_is_refused(): void
    {
        $this->signIn($this->staff(Role::Owner))->post('/admin/articles', $this->form([
            'publish_action' => 'publish', 'audio_file' => $this->fileWith(str_repeat("Not audio at all.\n", 200), 'notes.mp3', 'audio/mpeg'),
        ]))->assertSessionHasErrors('audio_file');

        $this->assertStringContainsString('it looks like a text file', session('errors')->first('audio_file'));
        $this->assertSame(0, PodcastAudio::query()->count());
    }

    public function test_a_truncated_mp3_header_with_no_audio_is_refused(): void
    {
        // An ID3 tag and one frame header: sniffed as MP3, but there is no playable audio.
        $bytes = "ID3\x04\x00\x00\x00\x00\x00\x00"."\xFF\xFB\x90\x00".str_repeat("\x00", 20);
        $this->signIn($this->staff(Role::Owner))->post('/admin/articles', $this->form([
            'publish_action' => 'publish', 'audio_file' => $this->fileWith($bytes, 'broken.mp3', 'audio/mpeg'),
        ]))->assertSessionHasErrors('audio_file');

        $this->assertSame(0, PodcastAudio::query()->count());
    }

    /**
     * GHSA-x8vm-gp4w-v29r (getID3 1.9.28, fixed in 1.9.29): a 56-byte M4A whose "iods" atom claims about 44.7 million
     * tracks made getID3 loop until PHP ran out of memory, a fatal error that the ingestor's try/catch cannot stop.
     * finfo accepts this file as M4A, so it reaches getID3 through the normal upload form. It runs in its own process
     * with a 256 MB limit, so a vulnerable getID3 fails this test quickly without stopping the rest of the suite.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_crafted_m4a_that_exhausted_memory_in_getid3_1_9_28_is_refused_with_a_plain_message(): void
    {
        ini_set('memory_limit', '256M');
        $atom = fn (string $type, string $data): string => pack('N', 8 + strlen($data)).$type.$data;
        $bytes = $atom('ftyp', 'M4A '.pack('N', 0).'M4A isom')
            .$atom('moov', $atom('iods', "\x00\x00\x00\x00"."\x10"."\xFF\xFF\xFF\x7F".str_repeat("\x00", 7)));
        // The file must pass the finfo check, or this test would not reach getID3 at all.
        $this->assertArrayHasKey((string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes), PodcastAudio::FORMATS);

        $this->signIn($this->staff(Role::Owner))->post('/admin/articles', $this->form([
            'publish_action' => 'publish', 'audio_file' => $this->fileWith($bytes, 'episode.m4a', 'audio/mp4'),
        ]))->assertSessionHasErrors(['audio_file' => 'The audio file could not be read. It may be damaged or only partly uploaded. Export it again as MP3 and upload it.']);

        $this->assertSame(0, PodcastAudio::query()->count());
        $this->assertSame(0, Article::query()->count());
    }

    public function test_the_size_limit_is_enforced_with_a_plain_message(): void
    {
        config(['media.max_audio_kb' => 5]);

        $this->signIn($this->staff(Role::Owner))->post('/admin/articles', $this->form([
            'publish_action' => 'publish', 'audio_file' => $this->upload('tone-3s.mp3'),
        ]))->assertSessionHasErrors('audio_file');

        $this->assertStringContainsString('too large', session('errors')->first('audio_file'));
        $this->assertSame(0, PodcastAudio::query()->count());
    }

    public function test_the_same_audio_uploaded_twice_is_stored_once_and_reused(): void
    {
        $owner = $this->staff(Role::Owner);
        $first = $this->publishEpisode($owner, ['title' => 'First']);
        $second = $this->publishEpisode($owner, ['title' => 'Second']);

        $this->assertSame(1, PodcastAudio::query()->count());
        $this->assertSame($first->audio_id, $second->audio_id);
    }

    public function test_an_infected_file_is_refused_and_audited(): void
    {
        $this->scannerSays('infected');

        $this->signIn($this->staff(Role::Owner))->post('/admin/articles', $this->form([
            'publish_action' => 'publish', 'audio_file' => $this->upload('tone-3s.mp3'),
        ]))->assertSessionHasErrors(['audio_file' => 'The file was rejected by the malware scanner and was not saved.']);

        $this->assertSame(0, PodcastAudio::query()->count());
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertTrue(AuditLog::query()->where('event', 'podcast_audio.rejected_malware')->exists());
    }

    public function test_without_a_working_scanner_audio_is_refused_unless_unscanned_files_are_allowed(): void
    {
        $this->scannerSays('unavailable');
        config(['media.allow_unscanned' => false]);

        $this->signIn($this->staff(Role::Owner))->post('/admin/articles', $this->form([
            'publish_action' => 'publish', 'audio_file' => $this->upload('tone-3s.mp3'),
        ]))->assertSessionHasErrors(['audio_file' => 'The audio file could not be checked for malware right now, so it was not saved. Please try again in a few minutes.']);
        $this->assertSame(0, PodcastAudio::query()->count());
    }

    public function test_a_scanner_error_refuses_the_audio_even_when_unscanned_files_are_allowed(): void
    {
        // (Separate test: controllers are cached on the route, so the scanner is bound before the first request.)
        $this->scannerSays('error');
        config(['media.allow_unscanned' => true]);
        $this->signIn($this->staff(Role::Owner))->post('/admin/articles', $this->form([
            'publish_action' => 'publish', 'audio_file' => $this->upload('tone-3s.mp3'),
        ]))->assertSessionHasErrors('audio_file');
        $this->assertSame(0, PodcastAudio::query()->count());
    }

    public function test_a_podcast_episode_without_audio_cannot_be_published_but_can_be_saved_as_draft(): void
    {
        $owner = $this->staff(Role::Owner);

        $this->signIn($owner)->post('/admin/articles', $this->form(['publish_action' => 'publish']))
            ->assertSessionHasErrors(['audio_file' => 'A podcast episode needs its audio file before it can be published. Choose the MP3 or M4A file under “Episode audio”, then publish.']);
        $this->assertSame(0, Article::query()->count());

        $this->signIn($owner)->post('/admin/articles', $this->form(['publish_action' => 'draft']))->assertSessionHasNoErrors();
        $this->assertSame('draft', Article::query()->firstOrFail()->status->value);
    }

    public function test_authors_cannot_publish_episodes_but_can_save_a_draft_with_audio(): void
    {
        $author = $this->staff(Role::Author);

        $this->signIn($author)->post('/admin/articles', $this->form(['publish_action' => 'publish', 'audio_file' => $this->upload('tone-3s.mp3')]))
            ->assertSessionHasErrors('status');
        $this->assertSame(0, Article::query()->count());

        $this->signIn($author)->post('/admin/articles', $this->form(['publish_action' => 'draft', 'audio_file' => $this->upload('tone-3s.mp3')]))
            ->assertSessionHasNoErrors();
        $article = Article::query()->firstOrFail();
        $this->assertSame('draft', $article->status->value);
        $this->assertNotNull($article->audio_id);
    }

    public function test_authors_cannot_attach_someone_elses_audio(): void
    {
        $owner = $this->staff(Role::Owner);
        $audioId = $this->publishEpisode($owner)->audio_id;

        $this->signIn($this->staff(Role::Author))->post('/admin/articles', $this->form(['publish_action' => 'draft', 'audio_id' => (string) $audioId]))
            ->assertSessionHasErrors(['audio_id' => 'That audio file cannot be used. Choose another one or upload the file again.']);
    }

    public function test_an_author_reuploading_someone_elses_audio_gets_their_own_copy_never_the_other_row(): void
    {
        $owner = $this->staff(Role::Owner);
        $ownersAudio = $this->publishEpisode($owner)->audio;
        $author = $this->staff(Role::Author);

        // Form path.
        $this->signIn($author)->post('/admin/articles', $this->form(['publish_action' => 'draft', 'audio_file' => $this->upload('tone-3s.mp3', 'mine.mp3')]))
            ->assertSessionHasNoErrors();
        $draft = Article::query()->where('user_id', $author->id)->firstOrFail();
        $this->assertNotSame($ownersAudio->id, $draft->audio_id);
        $authorsAudio = PodcastAudio::query()->findOrFail($draft->audio_id);
        $this->assertSame($author->id, $authorsAudio->uploaded_by);
        $this->assertSame('mine.mp3', $authorsAudio->original_name);
        $this->assertNotSame($ownersAudio->path, $authorsAudio->path);

        // The author's form lists only their own file.
        $html = (string) $this->signIn($author)->get('/admin/articles/create?kind=podcast')->assertOk()->getContent();
        $this->assertSame(1, preg_match('#<select name="audio_id"[^>]*>(.*?)</select>#s', $html, $select));
        $this->assertStringNotContainsString('<option value="'.$ownersAudio->id.'"', $select[1]);
        $this->assertStringContainsString('<option value="'.$authorsAudio->id.'"', $select[1]);

        // Parts path: the author's own copy is reused, the owner's row is never returned.
        $bytes = (string) file_get_contents(base_path('tests/fixtures/audio/tone-3s.mp3'));
        $response = $this->sendParts($author, $bytes, 'again.mp3')->assertOk();
        $this->assertSame($authorsAudio->id, $response->json('id'));
        $this->assertStringNotContainsString((string) $ownersAudio->original_name, (string) $response->getContent());
    }

    public function test_editors_and_the_owner_reuse_any_existing_copy(): void
    {
        $author = $this->staff(Role::Author);
        $this->signIn($author)->post('/admin/articles', $this->form(['publish_action' => 'draft', 'audio_file' => $this->upload('tone-3s.mp3')]))
            ->assertSessionHasNoErrors();
        $authorsAudio = PodcastAudio::query()->firstOrFail();

        $episode = $this->publishEpisode($this->staff(Role::Editor));
        $this->assertSame($authorsAudio->id, $episode->audio_id);
        $this->assertSame(1, PodcastAudio::query()->count());
    }

    public function test_when_the_audio_fails_after_the_cover_was_stored_the_cover_is_kept(): void
    {
        $this->signIn($this->staff(Role::Owner))->post('/admin/articles', $this->form([
            'publish_action' => 'publish', 'cover_file' => $this->photo(), 'audio_file' => $this->fileWith($this->png(), 'episode.mp3', 'audio/mpeg'),
        ]))->assertSessionHasErrors('audio_file')->assertSessionHasErrors('cover_kept');

        $media = Media::query()->firstOrFail();
        $this->assertSame((string) $media->id, session()->getOldInput('lead_media_id'));
        $this->assertSame(0, Article::query()->count());
    }

    public function test_when_the_save_fails_after_the_audio_was_stored_the_audio_stays_selected(): void
    {
        $owner = $this->staff(Role::Owner);

        $this->signIn($owner)->post('/admin/articles', $this->form([
            'publish_action' => 'publish', 'embargo_until' => now()->addDay()->format('Y-m-d\TH:i'), 'audio_file' => $this->upload('tone-3s.mp3'),
        ]))->assertSessionHasErrors('embargo_until')->assertSessionHasErrors('audio_kept');

        $audio = PodcastAudio::query()->firstOrFail();
        $this->assertSame((string) $audio->id, session()->getOldInput('audio_id'));
        $this->signIn($owner)->get('/admin/articles/create?kind=podcast')->assertSee('<option value="'.$audio->id.'" selected', false);

        $this->signIn($owner)->post('/admin/articles', $this->form(['publish_action' => 'publish', 'audio_id' => (string) $audio->id]))
            ->assertSessionHasNoErrors();
        $this->assertSame($audio->id, Article::query()->firstOrFail()->audio_id);
    }

    public function test_other_content_types_drop_podcast_fields(): void
    {
        $owner = $this->staff(Role::Owner);
        $audioId = $this->publishEpisode($owner)->audio_id;

        $this->signIn($owner)->post('/admin/articles', $this->form([
            'publish_action' => 'publish', 'kind' => 'news', 'title' => 'A news story', 'audio_id' => (string) $audioId, 'episode_number' => '4', 'explicit' => '1',
        ]))->assertSessionHasNoErrors();

        $news = Article::query()->where('title', 'A news story')->firstOrFail();
        $this->assertNull($news->audio_id);
        $this->assertNull($news->episode_number);
        $this->assertFalse($news->explicit);
    }

    public function test_changing_the_audio_needs_a_fresh_approval_hash_and_old_hashes_are_unchanged(): void
    {
        $base = ['category_id' => 1, 'title' => 'T', 'excerpt' => 'E', 'body' => 'B', 'body_format' => 'markdown', 'kind' => 'news'];

        // Articles without podcast data hash exactly as before the podcast fields existed.
        $this->assertSame(Article::fieldsHash($base), Article::fieldsHash($base + ['audio_id' => null, 'episode_number' => null, 'season_number' => null, 'explicit' => false]));
        $this->assertSame(Article::fieldsHash($base), Article::fieldsHash($base + ['explicit' => 0]));
        $this->assertNotSame(Article::fieldsHash($base + ['audio_id' => 1]), Article::fieldsHash($base + ['audio_id' => 2]));
        $this->assertNotSame(Article::fieldsHash($base), Article::fieldsHash($base + ['explicit' => true]));
    }

    // ---- Uploads in parts (the form's JavaScript path) -----------------------------------------------

    /** @return list<string> */
    private function parts(string $bytes, int $chunkBytes): array
    {
        return str_split($bytes, $chunkBytes);
    }

    private function sendParts(User $user, string $bytes, string $name, int $chunkKb = 4, ?string $uploadId = null): \Illuminate\Testing\TestResponse
    {
        config(['media.audio_chunk_kb' => $chunkKb]);
        $uploadId ??= (string) Str::uuid();
        $parts = $this->parts($bytes, $chunkKb * 1024);
        $response = null;
        foreach ($parts as $index => $part) {
            $response = $this->signIn($user)->postJson('/admin/podcast-audio', [
                'upload_id' => $uploadId, 'index' => $index, 'total' => count($parts), 'size' => strlen($bytes), 'name' => $name,
                'chunk' => UploadedFile::fake()->createWithContent('part', $part),
            ]);
            if ($index < count($parts) - 1) {
                $response->assertOk()->assertJson(['received' => $index + 1]);
            }
        }

        return $response;
    }

    public function test_a_large_file_uploaded_in_parts_is_reassembled_checked_and_published(): void
    {
        $owner = $this->staff(Role::Owner);
        $bytes = (string) file_get_contents(base_path('tests/fixtures/audio/tone-3s.mp3'));

        $response = $this->sendParts($owner, $bytes, 'Lagos traffic.mp3')->assertOk()->assertJson(['reused' => false]);
        $audio = PodcastAudio::query()->findOrFail($response->json('id'));
        $this->assertSame(hash('sha256', $bytes), $audio->sha256);
        $this->assertSame(strlen($bytes), $audio->size);
        $this->assertSame([], Storage::disk('local')->allFiles('podcast-uploads'));

        // The form then sends only the stored file's id.
        $this->signIn($owner)->post('/admin/articles', $this->form(['publish_action' => 'publish', 'audio_id' => (string) $audio->id]))
            ->assertSessionHasNoErrors();
        $this->assertSame('published', Article::query()->firstOrFail()->status->value);

        // Sending the same file again reuses the stored copy.
        $this->sendParts($owner, $bytes, 'copy.mp3')->assertOk()->assertJson(['id' => $audio->id, 'reused' => true]);
        $this->assertSame(1, PodcastAudio::query()->count());
    }

    public function test_a_repeated_part_is_not_appended_twice_and_parts_out_of_order_are_refused(): void
    {
        $owner = $this->staff(Role::Owner);
        config(['media.audio_chunk_kb' => 4]);
        $bytes = (string) file_get_contents(base_path('tests/fixtures/audio/tone-3s.mp3'));
        $parts = $this->parts($bytes, 4096);
        $id = (string) Str::uuid();
        $send = fn (int $index) => $this->signIn($owner)->postJson('/admin/podcast-audio', [
            'upload_id' => $id, 'index' => $index, 'total' => count($parts), 'size' => strlen($bytes), 'name' => 'x.mp3',
            'chunk' => UploadedFile::fake()->createWithContent('part', $parts[$index]),
        ]);

        $send(0)->assertOk();
        $send(0)->assertOk();
        $send(1)->assertOk();
        $send(1)->assertOk(); // retry after a lost response
        $send(3)->assertStatus(422)->assertJson(['message' => 'The upload was interrupted. Choose the audio file again.']);
    }

    public function test_parts_upload_refuses_files_over_the_limit_and_non_audio(): void
    {
        $owner = $this->staff(Role::Owner);
        config(['media.max_audio_kb' => 8, 'media.audio_chunk_kb' => 4]);
        $this->signIn($owner)->postJson('/admin/podcast-audio', [
            'upload_id' => (string) Str::uuid(), 'index' => 0, 'total' => 3, 'size' => 9000, 'name' => 'big.mp3',
            'chunk' => UploadedFile::fake()->createWithContent('part', str_repeat('a', 4096)),
        ])->assertStatus(422)->assertJsonPath('message', 'The audio file is too large: the limit is 0 MB. Export it at a lower quality (for example MP3 at 128 kbps) and try again.');

        config(['media.max_audio_kb' => 307200]);
        $this->sendParts($owner, $this->png(), 'cover.mp3')->assertStatus(422)
            ->assertJsonPath('message', 'Only MP3 and M4A audio files are accepted, and this file is not one (it looks like an image). Export the episode as an MP3 file and upload that.');
        $this->assertSame(0, PodcastAudio::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles('podcast-uploads'));
    }

    public function test_parts_upload_only_accepts_a_uuid_as_upload_id_and_prunes_abandoned_parts(): void
    {
        $owner = $this->staff(Role::Owner);
        foreach (['../../evil', 'a/b', str_repeat('a', 36)] as $bad) {
            $this->signIn($owner)->postJson('/admin/podcast-audio', [
                'upload_id' => $bad, 'index' => 0, 'total' => 1, 'size' => 10, 'name' => 'a.mp3',
                'chunk' => UploadedFile::fake()->createWithContent('part', '0123456789'),
            ])->assertStatus(422)->assertJsonValidationErrors('upload_id');
        }
        $this->assertSame([], Storage::disk('local')->allFiles());

        // An abandoned upload from another user, two days old, is removed when anyone starts a new upload.
        $stale = 'podcast-uploads/999/'.Str::uuid().'.part';
        Storage::disk('local')->put($stale, 'old');
        touch(Storage::disk('local')->path($stale), now()->subDays(2)->getTimestamp());
        $fresh = 'podcast-uploads/998/'.Str::uuid().'.part';
        Storage::disk('local')->put($fresh, 'in progress');

        config(['media.audio_chunk_kb' => 4]);
        $this->signIn($owner)->postJson('/admin/podcast-audio', [
            'upload_id' => (string) Str::uuid(), 'index' => 0, 'total' => 2, 'size' => 5000, 'name' => 'a.mp3',
            'chunk' => UploadedFile::fake()->createWithContent('part', str_repeat('x', 4096)),
        ])->assertOk();
        Storage::disk('local')->assertMissing($stale);
        Storage::disk('local')->assertExists($fresh);
    }

    public function test_parts_cannot_grow_the_file_beyond_the_declared_size(): void
    {
        $owner = $this->staff(Role::Owner);
        config(['media.audio_chunk_kb' => 4]);
        $id = (string) Str::uuid();
        $send = fn (int $index, int $bytes) => $this->signIn($owner)->postJson('/admin/podcast-audio', [
            'upload_id' => $id, 'index' => $index, 'total' => 2, 'size' => 5000, 'name' => 'a.mp3',
            'chunk' => UploadedFile::fake()->createWithContent('part', str_repeat('x', $bytes)),
        ]);

        $send(0, 4096)->assertOk();
        // The last part must be exactly the remaining 904 bytes.
        $send(1, 4096)->assertStatus(422)->assertJson(['message' => 'Part of the audio file arrived incomplete. Check your connection and try again.']);
        $this->assertSame(4096, Storage::disk('local')->size('podcast-uploads/'.$owner->id.'/'.$id.'.part'));
    }

    public function test_parts_upload_needs_upload_permission(): void
    {
        $this->signIn($this->staff(Role::Analyst))->postJson('/admin/podcast-audio', [
            'upload_id' => (string) Str::uuid(), 'index' => 0, 'total' => 1, 'size' => 10, 'name' => 'a.mp3',
            'chunk' => UploadedFile::fake()->createWithContent('part', '0123456789'),
        ])->assertForbidden();
    }

    // ---- Public pages ---------------------------------------------------------------------------------------

    public function test_the_episode_page_has_an_accessible_player_with_the_audio_and_duration(): void
    {
        $article = $this->publishEpisode($this->staff(Role::Owner), ['episode_number' => '7', 'season_number' => '1']);
        $audio = $article->audio;

        $this->get($article->url())->assertOk()
            ->assertSee('<audio controls preload="metadata">', false)
            ->assertSee('<source src="'.$audio->url().'" type="audio/mpeg">', false)
            ->assertSee('Listen to this episode')
            ->assertSee('Season 1 · Episode 7')
            ->assertSee('Length 3 sec')
            ->assertSee('href="'.$audio->url().'" download', false)
            ->assertSee('<link rel="alternate" type="application/rss+xml" title="The Naija Mirror Podcast" href="'.route('podcast.feed').'">', false)
            ->assertSee('Show notes');
    }

    public function test_the_episode_page_describes_a_podcast_episode_in_structured_data(): void
    {
        $article = $this->publishEpisode($this->staff(Role::Owner), ['episode_number' => '3']);
        $html = (string) $this->get($article->url())->assertOk()->getContent();

        preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m);
        $graph = json_decode($m[1], true, 512, JSON_THROW_ON_ERROR)['@graph'];
        $episode = collect($graph)->firstWhere('@type', 'PodcastEpisode');
        $this->assertNotNull($episode);
        $this->assertSame('Lagos traffic, explained', $episode['name']);
        $this->assertSame(3, $episode['episodeNumber']);
        $this->assertSame('AudioObject', $episode['associatedMedia']['@type']);
        $this->assertSame($article->audio->url(), $episode['associatedMedia']['contentUrl']);
        $this->assertSame('PT3S', $episode['associatedMedia']['duration']);
        $this->assertSame(route('podcast.feed'), $episode['partOfSeries']['webFeed']);
        $this->assertNotNull(collect($graph)->firstWhere('@type', 'BreadcrumbList'));
    }

    public function test_the_hub_lists_published_episodes_newest_first_with_inline_players(): void
    {
        $owner = $this->staff(Role::Owner);
        $older = $this->publishEpisode($owner, ['title' => 'Older episode']);
        $older->forceFill(['publish_at' => now()->subDays(2), 'first_published_at' => now()->subDays(2)])->save();
        $newer = $this->publishEpisode($owner, ['title' => 'Newer episode'], 'tone-2s.mp3');
        $this->signIn($owner)->post('/admin/articles', $this->form(['publish_action' => 'draft', 'title' => 'Draft episode']));

        $this->get('/podcast')->assertOk()
            ->assertSeeInOrder(['Newer episode', 'Older episode'])
            ->assertDontSee('Draft episode')
            ->assertSee('<audio controls preload="none" src="'.$newer->audio->url().'" aria-label="Play: Newer episode">', false)
            ->assertSee('2 sec')
            ->assertSee(route('podcast.feed'));
    }

    public function test_the_hub_has_a_truthful_empty_state(): void
    {
        $this->get('/podcast')->assertOk()->assertSee('No episodes yet.')->assertSee('noindex,follow', false);
    }

    public function test_the_front_page_shows_a_podcast_strip_without_mixing_episodes_into_the_news_blocks(): void
    {
        $owner = $this->staff(Role::Owner);
        $this->published($owner, null, ['title' => 'A lead news story', 'featured' => true]);
        $this->publishEpisode($owner, ['title' => 'Episode on the front page']);

        $html = (string) $this->get('/')->assertOk()->assertSee('Latest podcast')->getContent();
        $this->assertSame(1, substr_count($html, 'Episode on the front page</a>'));
        $this->assertStringContainsString('A lead news story', $html);
    }

    // ---- Feed and sitemap -----------------------------------------------------------------------------------

    public function test_the_podcast_feed_is_valid_rss_with_itunes_and_podcasting_20_elements(): void
    {
        config(['site.indexable' => true]);
        Setting::put('contact.editorial_email', 'editor@example.invalid');
        $owner = $this->staff(Role::Owner);
        $episode = $this->publishEpisode($owner, ['episode_number' => '2', 'season_number' => '1', 'explicit' => '1', 'cover_file' => $this->photo()]);
        $this->signIn($owner)->post('/admin/articles', $this->form(['publish_action' => 'draft', 'title' => 'Unpublished episode', 'audio_file' => $this->upload('tone-2s.mp3')]));
        $this->publishEpisode($owner, ['title' => 'Scheduled episode', 'publish_action' => 'draft']); // stays draft
        $this->assertSame(3, Article::query()->count());

        $response = $this->get('/podcast/feed.xml')->assertOk()->assertHeader('Content-Type', 'application/rss+xml; charset=UTF-8');
        $xml = simplexml_load_string((string) $response->getContent());
        $this->assertNotFalse($xml, 'The feed must be well-formed XML.');
        $ns = $xml->getDocNamespaces();
        $this->assertSame('http://www.itunes.com/dtds/podcast-1.0.dtd', $ns['itunes']);
        $this->assertSame('https://podcastindex.org/namespace/1.0', $ns['podcast']);

        $channel = $xml->channel;
        $itunes = $channel->children($ns['itunes']);
        $this->assertSame('The Naija Mirror Podcast', (string) $channel->title);
        $this->assertSame('en', (string) $channel->language);
        $this->assertSame(route('podcast'), (string) $channel->link);
        $this->assertStringContainsString('The Naija Mirror', (string) $channel->copyright);
        $this->assertSame('editor@example.invalid', (string) $itunes->owner->email);
        $this->assertSame('News', (string) $itunes->category->attributes()['text']);
        $this->assertSame('false', (string) $itunes->explicit);
        $this->assertStringEndsWith('/brand/podcast-artwork.jpg', (string) $itunes->image->attributes()['href']);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', (string) $channel->children($ns['podcast'])->guid);

        $this->assertCount(1, $channel->item, 'Only published, visible episodes are listed.');
        $item = $channel->item[0];
        $audio = $episode->audio;
        $this->assertSame('Lagos traffic, explained', (string) $item->title);
        $this->assertSame($episode->url(), (string) $item->guid);
        $this->assertSame($audio->url(), (string) $item->enclosure['url']);
        $this->assertSame((string) $audio->size, (string) $item->enclosure['length']);
        $this->assertSame('audio/mpeg', (string) $item->enclosure['type']);
        $this->assertNotFalse(strtotime((string) $item->pubDate));
        $itemItunes = $item->children($ns['itunes']);
        $this->assertSame('3', (string) $itemItunes->duration);
        $this->assertSame('2', (string) $itemItunes->episode);
        $this->assertSame('1', (string) $itemItunes->season);
        $this->assertSame('true', (string) $itemItunes->explicit);
        $this->assertSame($episode->leadMedia->url(1600), (string) $itemItunes->image->attributes()['href']);
        $this->assertStringContainsString('transport planners', (string) $item->children($ns['content'])->encoded);

        // Conditional requests, like the site feed.
        $this->get('/podcast/feed.xml', ['If-None-Match' => $response->headers->get('ETag')])->assertStatus(304);
    }

    public function test_the_feed_lists_nothing_while_the_site_is_not_indexable(): void
    {
        $this->publishEpisode($this->staff(Role::Owner));

        $xml = simplexml_load_string((string) $this->get('/podcast/feed.xml')->assertOk()->getContent());
        $this->assertCount(0, $xml->channel->item);
    }

    public function test_an_episode_kept_out_of_google_stays_in_the_podcast_feed_but_not_in_the_sitemaps(): void
    {
        config(['site.indexable' => true]);
        $owner = $this->staff(Role::Owner);
        $this->publishEpisode($owner);
        $quiet = $this->publishEpisode($owner, ['title' => 'Quiet episode', 'indexable' => '0']);
        $this->assertFalse($quiet->indexable);

        // Owner, 2026-12-13: search visibility is not distribution. Podcast apps still get the episode ...
        $xml = simplexml_load_string((string) $this->get('/podcast/feed.xml')->assertOk()->getContent());
        $this->assertCount(2, $xml->channel->item);
        $this->assertContains($quiet->url(), array_map(fn ($item) => (string) $item->link, iterator_to_array($xml->channel->item, false)));
        // ... search engines do not.
        $this->get('/sitemaps/articles-0.xml')->assertOk()->assertDontSee($quiet->url(), false);
        $this->get('/feed-index.xml')->assertOk()->assertDontSee($quiet->url(), false);
        $this->get($quiet->url())->assertOk()->assertSee('<meta name="robots" content="noindex,nofollow">', false);
        // A draft episode is never in it.
        $this->signIn($owner)->post('/admin/articles', $this->form(['title' => 'Draft episode', 'publish_action' => 'draft', 'audio_file' => $this->upload('tone-3s.mp3')]));
        $this->assertCount(2, simplexml_load_string((string) $this->get('/podcast/feed.xml')->getContent())->channel->item);
    }

    public function test_episodes_and_the_hub_are_in_the_sitemap(): void
    {
        config(['site.indexable' => true]);
        $episode = $this->publishEpisode($this->staff(Role::Owner));

        $this->get('/sitemaps/articles-0.xml')->assertOk()->assertSee('<loc>'.$episode->url().'</loc>', false);
        $this->get('/sitemaps/pages.xml')->assertOk()->assertSee('<loc>'.route('podcast').'</loc>', false);
    }

    // ---- Settings -------------------------------------------------------------------------------------------

    public function test_publisher_settings_set_the_podcast_title_and_only_accept_square_artwork(): void
    {
        $owner = $this->staff(Role::Owner);
        $wide = Media::create([
            'uuid' => (string) Str::uuid(), 'status' => Media::APPROVED, 'original_name' => 'wide.jpg', 'mime' => 'image/jpeg', 'size' => 1,
            'width' => 1600, 'height' => 900, 'sha256' => str_repeat('a', 64), 'alt' => 'Wide', 'scan_status' => 'clean',
            'variants' => [['format' => 'jpeg', 'width' => 1600, 'height' => 900, 'path' => 'media/x/1600.jpg']], 'uploaded_by' => $owner->id,
        ]);
        $square = Media::create([
            'uuid' => (string) Str::uuid(), 'status' => Media::APPROVED, 'original_name' => 'square.jpg', 'mime' => 'image/jpeg', 'size' => 1,
            'width' => 1600, 'height' => 1600, 'sha256' => str_repeat('b', 64), 'alt' => 'Square', 'scan_status' => 'clean',
            'variants' => [['format' => 'jpeg', 'width' => 1600, 'height' => 1600, 'path' => 'media/y/1600.jpg']], 'uploaded_by' => $owner->id,
        ]);

        $this->signIn($owner)->put('/admin/settings', ['podcast__artwork_media_id' => (string) $wide->id])
            ->assertSessionHasErrors(['podcast__artwork_media_id' => 'Podcast artwork must be an approved, square image of at least 1600 × 1600 pixels.']);

        $this->signIn($owner)->put('/admin/settings', [
            'podcast__title' => 'Mirror Conversations', 'podcast__artwork_media_id' => (string) $square->id, 'podcast__owner_email' => 'podcast@example.invalid',
        ])->assertSessionHasNoErrors();

        config(['site.indexable' => true]);
        $feed = (string) $this->get('/podcast/feed.xml')->assertOk()->getContent();
        $this->assertStringContainsString('<title>Mirror Conversations</title>', $feed);
        $this->assertStringContainsString('<itunes:email>podcast@example.invalid</itunes:email>', $feed);
        $this->assertStringContainsString('media/y/1600.jpg', $feed);
        $this->get('/podcast')->assertSee('<h1>Mirror Conversations</h1>', false);
    }
}
