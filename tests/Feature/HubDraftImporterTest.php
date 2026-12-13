<?php

namespace Tests\Feature;

use App\Enums\ArticleStatus;
use App\Enums\Role;
use App\Models\Article;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\PublicProject;
use App\Services\Editorial\HubDraftImporter;
use App\Services\Newsroom\NewsroomAccount;
use App\Support\EditorTrail;
use App\Support\Hubs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * The hub draft importer (hub-drafts:import, owner instruction of 2026-12-13): the drafts in the repository pass every
 * check; only drafts marked approved are loaded, under a named staff member (never the newsroom system account); an
 * explainer becomes a DRAFT story through ArticleWorkflow and a tracker record an UNPUBLISHED, unverified project;
 * each draft loads once (by path and content hash, not title); nothing is ever published, and nothing is written on a
 * refusal.
 */
class HubDraftImporterTest extends TestCase
{
    use RefreshDatabase;

    private const DRAFTS = 'docs/newsroom/hub-drafts';

    private const VOTING = 'docs/newsroom/hub-drafts/nigeria-elections-explained/how-voting-works-at-your-polling-unit.md';

    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        // The sections the drafts are filed in all come from migrations: South-East and Igbo heritage (and their topics)
        // from the Igbo desk migration, Elections (under Politics) from the elections section migration.
        $this->tmp = storage_path('framework/testing/hub-drafts-'.uniqid());
        File::ensureDirectoryExists($this->tmp);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tmp);
        parent::tearDown();
    }

    /** A copy of a repository draft with its front matter changed. */
    private function draftCopy(string $relative, array $changes = [], ?callable $body = null): string
    {
        $text = str_replace("\r\n", "\n", File::get(base_path($relative)));
        preg_match('/\A---\n(.*?)\n---\n(.*)\z/s', $text, $m);
        $meta = array_merge(json_decode($m[1], true), $changes);
        $path = $this->tmp.'/'.basename($relative);
        File::put($path, "---\n".json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n---\n".($body ? $body($m[2]) : $m[2]));

        return $path;
    }

    private function approved(): array
    {
        return ['review_status' => 'approved', 'approved_by' => 'Test Editor', 'approved_on' => now()->toDateString()];
    }

    /** A copy of the tracker file with the given records approved. */
    private function trackerCopy(array $approve = []): string
    {
        $data = json_decode(File::get(base_path(HubDraftImporter::TRACKER_FILE)), true);
        foreach ($data['records'] as &$record) {
            if (in_array($record['id'], $approve, true)) {
                $record = array_merge($record, $this->approved());
            }
        }
        $path = $this->tmp.'/tracker.json';
        File::put($path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $path;
    }

    public function test_the_elections_section_exists_under_politics_from_a_migration(): void
    {
        $elections = Category::query()->where('slug', 'elections')->sole();
        $this->assertSame('politics', $elections->parent?->slug);
        $this->assertSame('Elections', $elections->name);
        // Running the seeder afterwards changes nothing (it uses the same slug).
        $this->seed();
        $this->assertSame(1, Category::query()->where('slug', 'elections')->count());
    }

    public function test_every_explainer_draft_in_the_repository_passes_the_checks_and_awaits_review(): void
    {
        $files = File::glob(base_path(self::DRAFTS.'/*/*.md'));
        $hubs = [];
        $ids = [];
        $this->assertGreaterThanOrEqual(6, count($files));
        foreach ($files as $file) {
            $read = app(HubDraftImporter::class)->readArticle($file);
            $this->assertSame([], $read['problems'], basename($file));
            // Nothing in the repository is pre-approved: an editor signs each draft off.
            $this->assertFalse($read['approved'], basename($file));
            $this->assertSame('pending', $read['meta']['review_status']);
            $this->assertSame(basename(dirname($file)), $read['meta']['hub'], 'A draft lives in the folder of its hub.');
            foreach ($read['meta']['sources'] as $source) {
                $this->assertMatchesRegularExpression('#^https://#', $source['url']);
                $this->assertNotEmpty($source['accessed_on']);
            }
            $hubs[$read['meta']['hub']] = true;
            $ids[] = $read['meta']['draft_id'];
        }
        // Every draft has its own stable id.
        $this->assertSame(count($files), count(array_unique($ids)));
        // Every hub has drafts.
        $this->assertEqualsCanonicalizing(array_keys(Hubs::all()), array_keys($hubs));
    }

    public function test_an_approved_explainer_loads_as_an_unpublished_draft_with_its_sources(): void
    {
        config(['site.indexable' => true]);
        $editor = $this->staff(Role::Editor);
        $path = $this->draftCopy(self::VOTING, $this->approved());

        $this->artisan('hub-drafts:import', ['kind' => 'article', 'target' => $path, '--author' => $editor->id])
            ->expectsOutputToContain('Loaded as DRAFT story')->assertSuccessful();

        $article = Article::query()->sole();
        $this->assertSame(ArticleStatus::Draft, $article->status);
        $this->assertNull($article->publish_at);
        $this->assertNull($article->first_published_at);
        $this->assertFalse($article->isVisible());
        // Byline: the staff member who loaded it. Not an automated story.
        $this->assertSame($editor->id, $article->user_id);
        $this->assertFalse((bool) $article->ai_generated);
        $this->assertSame('explainer', $article->kind->value);
        $this->assertSame('markdown', $article->body_format);
        $this->assertSame('elections', $article->category->slug);
        $this->assertStringContainsString('## The steps, in INEC', $article->body);

        $sources = $article->sourceRecords()->get();
        $this->assertCount(4, $sources);
        $this->assertSame('https://inecnigeria.org/voters/education', $sources[0]->url);
        $this->assertSame('2026-12-13', $sources[0]->accessed_on->toDateString());
        $this->assertSame('official', $sources[0]->source_type);

        // Written through ArticleWorkflow: revisions and audit entries exist.
        $this->assertGreaterThanOrEqual(2, $article->revisions()->count());
        $this->assertTrue(AuditLog::query()->where('event', 'article.created')->exists());
        $this->assertTrue(AuditLog::query()->where('event', 'article.hub_draft_imported')->exists());
        $loaded = AuditLog::query()->where('event', HubDraftImporter::LOADED_EVENT)->sole();
        $this->assertStringStartsWith('article ', $loaded->subject);
        $this->assertSame(64, strlen($loaded->context['sha256']));
        $this->assertSame('console', $loaded->context['via']);

        // Nothing reaches readers: the story page does not exist publicly and the hub still lists nothing.
        $this->get($article->url())->assertNotFound();
        $this->assertSame(0, Hubs::stories('nigeria-elections-explained')->count());
    }

    public function test_an_author_can_load_an_explainer_and_the_system_account_or_a_missing_author_cannot(): void
    {
        $desk = app(NewsroomAccount::class)->ensure();
        $this->artisan('hub-drafts:import', ['kind' => 'article', 'target' => $this->draftCopy(self::VOTING, $this->approved())])
            ->expectsOutputToContain('--author')->assertFailed();
        $this->artisan('hub-drafts:import', ['kind' => 'article', 'target' => $this->draftCopy(self::VOTING, $this->approved()), '--author' => $desk->id])
            ->expectsOutputToContain('system account cannot load')->assertFailed();
        $this->artisan('hub-drafts:import', ['kind' => 'article', 'target' => $this->draftCopy(self::VOTING, $this->approved()), '--author' => $this->staff(Role::Analyst)->id])
            ->expectsOutputToContain('may not create stories')->assertFailed();
        $this->artisan('hub-drafts:import', ['kind' => 'article', 'target' => $this->draftCopy(self::VOTING, $this->approved()), '--author' => $this->staff(Role::Author, ['is_active' => false])->id])
            ->expectsOutputToContain('may not create stories')->assertFailed();
        $this->assertSame(0, Article::query()->count());

        $author = $this->staff(Role::Author);
        $path = $this->draftCopy('docs/newsroom/hub-drafts/igbo-culture-diaspora/igbo-ukwu-what-was-found-and-how-old.md', $this->approved());

        $this->artisan('hub-drafts:import', ['kind' => 'article', 'target' => $path, '--author' => $author->id])->assertSuccessful();

        $article = Article::query()->sole();
        $this->assertSame($author->id, $article->user_id);
        $this->assertFalse((bool) $article->ai_generated);
        $this->assertSame(ArticleStatus::Draft, $article->status);
        $this->assertSame(['igbo-heritage'], $article->tags()->pluck('slug')->all());
    }

    public function test_a_draft_that_is_not_approved_is_refused_and_nothing_is_written(): void
    {
        $editor = $this->staff(Role::Editor)->id;

        $this->artisan('hub-drafts:import', ['kind' => 'article', 'target' => self::VOTING, '--author' => $editor])
            ->expectsOutputToContain('Not approved')->expectsOutputToContain('Nothing was loaded.')->assertFailed();
        // "approved" without the reviewer's name, or without a real review date that is not in the future, does not count.
        foreach ([['approved_by' => ''], ['approved_on' => '2099-99-99'], ['approved_on' => '2026-02-30'], ['approved_on' => now()->addDay()->toDateString()], ['approved_on' => null]] as $bad) {
            $path = $this->draftCopy(self::VOTING, array_merge($this->approved(), $bad));
            $this->artisan('hub-drafts:import', ['kind' => 'article', 'target' => $path, '--author' => $editor])
                ->expectsOutputToContain('Not approved')->assertFailed();
        }

        $this->assertSame(0, Article::query()->count());
    }

    public function test_a_draft_is_loaded_only_once_even_after_its_title_changes_and_a_dry_run_writes_nothing(): void
    {
        $editor = $this->staff(Role::Editor)->id;
        $path = $this->draftCopy(self::VOTING, $this->approved());

        $this->artisan('hub-drafts:import', ['kind' => 'article', 'target' => $path, '--dry-run' => true])
            ->expectsOutputToContain('passes the checks and is approved')->assertSuccessful();
        $this->assertSame(0, Article::query()->count());

        $this->artisan('hub-drafts:import', ['kind' => 'article', 'target' => $path, '--author' => $editor])->assertSuccessful();
        File::copy($path, $moved = $this->tmp.'/moved-copy.md');
        // An editor retitles the story in the newsroom: the same file is still refused.
        Article::query()->sole()->forceFill(['title' => 'A new headline chosen by the editor'])->saveQuietly();
        $this->artisan('hub-drafts:import', ['kind' => 'article', 'target' => $path, '--author' => $editor])
            ->expectsOutputToContain('already loaded')->assertFailed();
        // The draft file edited (new title in the file): still the same draft_id, refused.
        $edited = $this->draftCopy(self::VOTING, array_merge($this->approved(), ['title' => 'Another title in the file']));
        $this->artisan('hub-drafts:import', ['kind' => 'article', 'target' => $edited, '--author' => $editor])
            ->expectsOutputToContain('already loaded')->assertFailed();
        // The same draft copied elsewhere, as when it is copied into the production container: refused, because the
        // key is the draft's own draft_id, not its location.
        $this->artisan('hub-drafts:import', ['kind' => 'article', 'target' => $moved, '--author' => $editor])
            ->expectsOutputToContain('already loaded')->assertFailed();
        // The same story under a different draft_id and different approval details: refused by its content hash
        // (title, deck, body and sources).
        $renamed = $this->draftCopy(self::VOTING, ['draft_id' => 'hub-a-different-id', 'review_status' => 'approved', 'approved_by' => 'Another Editor', 'approved_on' => '2026-12-01']);
        $this->artisan('hub-drafts:import', ['kind' => 'article', 'target' => $renamed, '--author' => $editor])
            ->expectsOutputToContain('already loaded')->assertFailed();

        $this->assertSame(1, Article::query()->count());
    }

    public function test_nothing_is_loaded_when_the_lock_store_is_unreachable(): void
    {
        Cache::shouldReceive('lock')->andThrow(new \RuntimeException('Connection refused'));

        $this->artisan('hub-drafts:import', ['kind' => 'article', 'target' => $this->draftCopy(self::VOTING, $this->approved()), '--author' => $this->staff(Role::Editor)->id])
            ->expectsOutputToContain('Could not take the load lock')->expectsOutputToContain('Nothing was loaded.')->assertFailed();
        $this->assertSame(0, Article::query()->count());
    }

    public function test_the_checks_catch_unsafe_or_incomplete_drafts(): void
    {
        $importer = app(HubDraftImporter::class);
        $problems = fn (array $changes, ?callable $body = null) => implode(' | ', $importer->readArticle($this->draftCopy(self::VOTING, $changes, $body))['problems']);

        $this->assertStringContainsString('Unknown hub', $problems(['hub' => 'no-such-hub']));
        $this->assertStringContainsString('Unknown section', $problems(['section' => 'no-such-section']));
        $this->assertStringContainsString('Unknown topic', $problems(['topics' => ['no-such-topic']]));
        $this->assertStringContainsString('kind must be', $problems(['kind' => 'opinion']));
        $this->assertStringContainsString('would not appear on the hub', $problems(['section' => 'politics']));
        $this->assertStringContainsString('At least one source', $problems(['sources' => []]));
        $this->assertStringContainsString('accessed on', $problems(['sources' => [['title' => 'X', 'url' => 'https://inecnigeria.org/', 'type' => 'official']]]));
        $this->assertStringContainsString('url', $problems(['sources' => [['title' => 'X', 'url' => 'javascript:alert(1)', 'type' => 'official', 'accessed_on' => '2026-12-13']]]));
        $this->assertStringContainsString('table', $problems([], fn ($b) => $b."\n| a | b |\n|---|---|\n| 1 | 2 |\n"));
        $this->assertStringContainsString('written by AI', $problems([], fn ($b) => $b."\nThis explainer was written by AI.\n"));
        $this->assertStringContainsString('placeholder', $problems([], fn ($b) => $b."\nTODO: add the figures.\n"));
        $this->assertStringContainsString('too short', $problems([], fn () => 'Short body.'));
        $this->assertStringContainsString('raw HTML', $problems([], fn ($b) => $b."\n<script>alert(1)</script>\n"));
        $this->assertStringContainsString('raw HTML', $problems([], fn ($b) => $b."\n<iframe src=\"https://example.com\"></iframe>\n"));
        $this->assertStringContainsString('unsafe link', $problems([], fn ($b) => $b."\n[click](javascript:alert(1))\n"));
        $this->assertStringContainsString('unsafe link', $problems([], fn ($b) => $b."\n[x](data:text/html;base64,AAAA)\n"));
        $this->assertStringContainsString('longer than the newsroom allows', $problems([], fn ($b) => $b.str_repeat(' word', 20001)));
        $this->assertStringContainsString('unsafe link', $problems([], fn ($b) => $b."\n[click](javascript&#58;alert(1))\n"));
        $this->assertStringContainsString('unsafe link', $problems([], fn ($b) => $b."\n[x]: data:text/html;base64,AAAA\n"));
        $this->assertStringContainsString('draft_id is required', $problems(['draft_id' => null]));
        $this->assertStringContainsString('draft_id is required', $problems(['draft_id' => 'Has Spaces']));
        $this->assertStringContainsString('draft_id is required', $problems(['draft_id' => "hub-trailing-newline\n"]));
        $this->assertStringContainsString('unsafe link', $problems([], fn ($b) => $b."\n[x]: jav&#97;script:alert(1)\n"));
        // Prose with angle brackets is not HTML, and neither is a markdown autolink.
        $this->assertStringNotContainsString('raw HTML', $problems([], fn ($b) => $b."\nVoters aged < thirty and > fifty.\n"));
        $this->assertStringNotContainsString('raw HTML', $problems([], fn ($b) => $b."\nSee <https://inecnigeria.org/>.\n"));
        $this->assertStringContainsString('front matter', implode(' ', $importer->readArticle(base_path('README.md'))['problems']));
    }

    public function test_every_tracker_candidate_passes_the_trackers_own_rules(): void
    {
        $file = base_path(HubDraftImporter::TRACKER_FILE);
        $data = json_decode(File::get($file), true);
        $this->assertNotEmpty($data['records']);
        foreach ($data['records'] as $record) {
            $read = app(HubDraftImporter::class)->readTracker($file, $record['id']);
            $this->assertSame([], $read['problems'], $record['id']);
            $this->assertFalse($read['approved'], $record['id']);
            $fields = $record['fields'];
            // An amount only with the document that states it; a promise only with where it was made.
            if ($fields['budget_ngn'] !== null || $fields['released_ngn'] !== null) {
                $this->assertNotEmpty($fields['amount_source_url'], $record['id']);
            }
            $this->assertNotEmpty($fields['promise_text'], $record['id']);
            $this->assertNotEmpty($fields['promise_source_url'], $record['id']);
            $this->assertSame('Imo', $fields['state']);
            $this->assertSame('unknown', $fields['project_status'], 'Status stays unclear until a reporter checks the ground.');
        }
        // Records still missing a documented promise are listed apart and cannot be loaded.
        $notReady = $data['not_ready'][0]['id'];
        $this->assertStringContainsString('not ready', implode(' ', app(HubDraftImporter::class)->readTracker($file, $notReady)['problems']));
    }

    public function test_an_approved_tracker_record_loads_unpublished_and_unverified_and_its_loader_cannot_verify_it(): void
    {
        $editor = $this->staff(Role::Editor);
        $id = 'imo-2026-owerri-okpala-owerrinta-road';
        $file = $this->trackerCopy([$id]);

        $this->artisan('hub-drafts:import', ['kind' => 'tracker', 'target' => $id, '--file' => $file, '--author' => $editor->id])
            ->expectsOutputToContain('Loaded as UNPUBLISHED tracker record')->assertSuccessful();

        $project = PublicProject::query()->sole();
        $this->assertSame('draft', $project->status);
        $this->assertNull($project->verified_at);
        $this->assertNull($project->published_at);
        $this->assertFalse($project->isLive());
        $this->assertSame(120000000000, $project->budget_ngn);
        $this->assertSame(75622127201, $project->released_ngn);
        $this->assertNull($project->spent_ngn);
        $this->assertTrue($project->amountsVerified());
        $this->assertSame('unknown', $project->project_status);
        $this->assertSame(2, $project->sources()->count());
        $this->assertSame('2026-10-27', $project->updates()->sole()->happened_on->toDateString());
        $this->assertTrue(EditorTrail::isIneligibleVerifier($project, $editor->id));
        $this->assertTrue(AuditLog::query()->where('event', 'politics.public project.created')->exists());

        // Not public: the hub's tracker and the project page show nothing.
        $this->assertCount(0, Hubs::trackerProjects('imo-south-east-promises'));
        $this->get(route('accountability.project', $project->slug))->assertNotFound();

        // Once only.
        $this->assertTrue(AuditLog::query()->where('event', 'politics.public project.source_added')->exists());
        $this->assertTrue(AuditLog::query()->where('event', 'politics.public project.update_added')->exists());
        $this->assertSame('tracker '.$id, AuditLog::query()->where('event', HubDraftImporter::LOADED_EVENT)->sole()->subject);

        // Once only, even after the record is retitled in the newsroom.
        $project->forceFill(['title' => 'Owerri–Okpala–Owerrinta road (retitled)'])->saveQuietly();
        $this->artisan('hub-drafts:import', ['kind' => 'tracker', 'target' => $id, '--file' => $file, '--author' => $editor->id])
            ->expectsOutputToContain('already loaded')->assertFailed();
        $this->assertSame(1, PublicProject::query()->count());
    }

    public function test_tracker_records_are_refused_when_not_approved_or_loaded_by_someone_without_the_right(): void
    {
        $id = 'imo-2026-state-water-projects';

        $this->artisan('hub-drafts:import', ['kind' => 'tracker', 'target' => $id])
            ->expectsOutputToContain('--author')->assertFailed();
        $this->artisan('hub-drafts:import', ['kind' => 'tracker', 'target' => $id, '--author' => $this->staff(Role::Editor)->id])
            ->expectsOutputToContain('Not approved')->assertFailed();
        $this->artisan('hub-drafts:import', ['kind' => 'tracker', 'target' => $id, '--file' => $this->trackerCopy([$id]), '--author' => $this->staff(Role::Author)->id])
            ->expectsOutputToContain('may not manage the tracker')->assertFailed();
        $this->artisan('hub-drafts:import', ['kind' => 'tracker', 'target' => $id, '--file' => $this->trackerCopy([$id]), '--author' => app(NewsroomAccount::class)->ensure()->id])
            ->expectsOutputToContain('system account cannot load')->assertFailed();
        $this->artisan('hub-drafts:import', ['kind' => 'tracker', 'target' => $id, '--dry-run' => true])
            ->expectsOutputToContain('not approved yet')->assertSuccessful();

        $this->assertSame(0, PublicProject::query()->count());
    }
}
