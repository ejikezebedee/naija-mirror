<?php

namespace Tests\Feature\Newsroom;

use App\Enums\Role;
use App\Models\Article;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Correction;
use App\Models\Media;
use App\Models\NewsroomCoverProposal;
use App\Models\NewsroomPackage;
use App\Models\NewsroomToken;
use App\Models\Setting;
use App\Services\AuditLogger;
use App\Services\NewsEngine\NewsEngine;
use App\Services\Newsroom\AskFirst;
use App\Services\Newsroom\DrawnCovers;
use App\Services\Newsroom\EditorialGates;
use App\Services\Newsroom\NewsroomDesk;
use App\Services\Newsroom\PackageRules;
use App\Services\Newsroom\TransferProof;
use App\Support\StoryCover;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Tests\TestCase;

/**
 * Two engines at the newsroom API: each works in its own field (football: the stories of transfer-mirror; the live
 * newsroom: all others), and each has its own pause and its own numbers of the day. SIMULATION: the pages and the DNS
 * answers are made up (NewsroomApiHelpers), and the keys are made here.
 */
class TwoEnginesTest extends TestCase
{
    use NewsroomApiHelpers;
    use RefreshDatabase;

    private const NOTE = 'The number of the rate is written out in full now.';

    /** @var array<string, array<string, string>> engine => role => secret */
    private array $keys = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNewsroom();
        $this->fakeWeb();
        Category::query()->create(['slug' => 'transfer-mirror', 'name' => 'Transfer Mirror', 'description' => 'Football.', 'parent_id' => $this->category('sports')->id]);
        foreach (['research' => ['stories:submit', 'media:submit', 'stories:read'], 'verify' => ['stories:verify', 'stories:read'], 'publish' => ['stories:publish', 'stories:correct', 'stories:unpublish', 'stories:cover', 'stories:read']] as $role => $scopes) {
            $this->keys['news'][$role] = $this->{$role.'Secret'};
            $this->keys['football'][$role] = NewsroomToken::issue('football-'.$role.'-20261228', $scopes, 90)[1];
        }
        // Every story here has the same made-up sources; the search for duplicates has tests of its own.
        config(['newsroom_api.gates.duplicate_days' => -1, 'newsroom_api.gates.duplicate_package_hours' => -1, 'newsroom_api.min_gap_seconds' => 0]);
        $this->apart();
        // The owner has said that football may go out by itself; what holds while he is asked first has tests of its own.
        AskFirst::keep(false);
    }

    /** Both engines are on the server: the live newsroom's knows its submitting key by name, football's keys all begin the same way. */
    private function apart(string $prefix = 'football-', string $name = 'research-pc'): void
    {
        config(['news_engine.token' => $name, 'news_engine.football.token_prefix' => $prefix]);
    }

    private function package(string $engine, array $change = []): array
    {
        return $this->validPackage($change + ($engine === 'football' ? ['section' => 'transfer-mirror', 'headline' => 'Central Bank of Nigeria wins the cup final with a late goal',
            'summary' => 'The team of the central bank won the match in Abuja, and the coach was pleased with the goal and with his players.'] : ['section' => 'business']));
    }

    private function checked(string $engine, array $change = [], ?string $by = null): int
    {
        $keys = $this->keys[$by ?? $engine];
        $submitted = $this->api('POST', '/packages', $this->package($engine, $change), $keys['research'])->assertCreated();
        $id = (int) $submitted->json('package.id');
        $this->pass($id, $keys['verify'])->assertOk();

        return $id;
    }

    private function pass(int $id, string $secret, string $verdict = 'pass'): TestResponse
    {
        return $this->api('POST', '/packages/'.$id.'/verification', ['verdict' => $verdict, 'unsupported_statements' => [], 'content_hash' => NewsroomPackage::query()->findOrFail($id)->content_hash], $secret);
    }

    private function publish(string $engine, array $change = []): TestResponse
    {
        return $this->api('POST', '/packages/'.$this->checked($engine, $change).'/publish', [], $this->keys[$engine]['publish']);
    }

    private function live(string $engine, array $change = []): Article
    {
        return Article::query()->findOrFail((int) $this->publish($engine, $change)->assertOk()->json('article.id'));
    }

    /** @return array<string, mixed> */
    private function changeOf(Article $article, int $number = 1): array
    {
        return ['headline' => $article->title.', '.['the bank says', 'officials say'][$number - 1],
            'change' => ['story' => $article->id, 'revision' => $article->fresh()->revision, 'type' => 'update', 'note' => self::NOTE]];
    }

    private function refuse(string $engine, string $stage): void
    {
        match ($stage) {
            'submit' => $this->api('POST', '/packages', $this->package($engine, ['headline' => 'Short']), $this->keys[$engine]['research'])->assertUnprocessable(),
            'verification' => $this->pass((int) $this->api('POST', '/packages', $this->package($engine), $this->keys[$engine]['research'])->assertCreated()->json('package.id'), $this->keys[$engine]['verify'], 'fail')->assertUnprocessable(),
            default => $this->desk($engine)->recordRefusal($stage, 'test'),
        };
    }

    private function desk(string $engine): NewsroomDesk
    {
        return app(NewsroomDesk::class)->for(new NewsEngine($engine));
    }

    private static function other(string $engine): string
    {
        return $engine === 'football' ? 'news' : 'football';
    }

    /** @return array<string, array{string}> */
    public static function engines(): array
    {
        return ['the football engine' => ['football'], 'the live newsroom' => ['news']];
    }

    // S8: the pause and the numbers of the day.

    #[DataProvider('engines')]
    public function test_refusals_of_one_engine_pause_only_that_engine(string $engine): void
    {
        $owner = $this->staff(Role::Owner);
        $other = self::other($engine);
        config(['newsroom_api.refusals_to_pause' => 3, 'newsroom_api.refusals_to_pause_verification' => 3]);
        $ready = $this->checked($engine);
        foreach (['verification', 'publish', 'cover', 'submit'] as $stage) {
            $this->refuse($other, $stage);
        }
        $this->refuse($engine, 'submit');
        $this->refuse($engine, 'submit');
        $this->assertSame([2, 1], [$this->desk($engine)->refusals('submit'), $this->desk($other)->refusals('submit')]);
        // A success of the other engine is none of this one.
        $this->publish($other)->assertOk();
        $this->assertSame([2, 0], [$this->desk($engine)->refusals('submit'), $this->desk($other)->refusals('submit')]);
        $this->refuse($engine, 'submit');

        $this->assertStringContainsString('3 server refusals in a row at the submit stage', (string) $this->desk($engine)->pausedReason());
        $this->assertNull($this->desk($other)->pausedReason());
        $name = $engine === 'football' ? 'The football engine' : 'The live newsroom';
        $this->api('POST', '/packages/'.$ready.'/publish', [], $this->keys[$engine]['publish'])->assertStatus(423)->assertJsonPath('error.code', 'desk_paused')->assertJsonPath('error.message', $name.' is paused: '.$this->desk($engine)->pausedReason());
        $this->publish($other)->assertOk();
        $this->assertStringContainsString($name.' paused itself: 3 server refusals', (string) json_encode($owner->unreadNotifications()->sole()->data));
        $this->assertSame($engine, AuditLog::query()->where('event', 'newsroom.paused')->sole()->context['engine'] ?? null);

        // Going on again is for the engine that stood still.
        $this->desk($other)->resume();
        $this->assertNotNull($this->desk($engine)->pausedReason());
        $this->assertTrue($this->desk($engine)->resume());
        $this->api('POST', '/packages/'.$ready.'/publish', [], $this->keys[$engine]['publish'])->assertOk();
    }

    #[DataProvider('engines')]
    public function test_a_retraction_stops_only_the_engine_whose_story_it_is(string $engine): void
    {
        $other = self::other($engine);
        [$first, $second, $theirs] = [$this->live($engine), $this->live($engine), $this->live($other)];
        $this->api('POST', '/stories/'.$first->id.'/corrections', ['type' => 'retraction', 'note' => 'This story was wrong and is taken back.'], $this->keys[$engine]['publish'])->assertCreated()->assertJsonPath('desk_paused', true);
        $this->assertNotNull($this->desk($engine)->pausedReason());
        $this->assertNull($this->desk($other)->pausedReason());
        $this->api('POST', '/stories/'.$theirs->id.'/corrections', ['type' => 'update', 'note' => self::NOTE], $this->keys[$other]['publish'])->assertCreated()->assertJsonPath('desk_paused', false);
        // The note of the second does not fit into the day any more: the story goes down and again only its engine stands still.
        $this->desk($engine)->resume();
        $this->api('POST', '/stories/'.$second->id.'/unpublish', ['reason' => 'This story was wrong and is taken back.', 'retraction' => true], $this->keys[$engine]['publish'])->assertOk()->assertJsonPath('retraction_filed', false)->assertJsonPath('desk_paused', true);
        $this->assertNull($this->desk($other)->pausedReason());
        // A retraction that a person writes: the section of the story says whose it is.
        $this->desk($engine)->resume();
        Correction::query()->create(['article_id' => $theirs->id, 'user_id' => $this->staff(Role::Owner)->id, 'type' => 'retraction', 'note' => 'Taken back by a person here.', 'published_at' => now()]);
        $this->assertSame([true, false], [$this->desk($engine)->pausedReason() === null, $this->desk($other)->pausedReason() === null]);
    }

    public function test_the_main_switch_stops_both(): void
    {
        $ready = ['news' => $this->checked('news'), 'football' => $this->checked('football')];
        Setting::put('newsroom.ai_enabled', false);
        foreach ($ready as $engine => $id) {
            $this->api('POST', '/packages/'.$id.'/publish', [], $this->keys[$engine]['publish'])->assertStatus(423)->assertJsonPath('error.code', 'desk_disabled');
            $this->assertFalse($this->desk($engine)->enabled());
        }
        Setting::put('newsroom.ai_enabled', true);
        foreach ($ready as $engine => $id) {
            $this->api('POST', '/packages/'.$id.'/publish', [], $this->keys[$engine]['publish'])->assertOk();
        }
    }

    #[DataProvider('engines')]
    public function test_the_stories_of_one_engine_take_no_place_from_the_other(string $engine): void
    {
        $other = self::other($engine);
        config(['newsroom_api.daily_limit' => 2]);
        $this->publish($engine)->assertOk();
        $this->publish($engine)->assertOk();
        $this->publish($engine)->assertStatus(429)->assertJsonPath('error.code', 'daily_limit');
        $status = fn (string $which) => $this->api('GET', '/status', [], $this->keys[$which]['research'])->assertOk()->assertJsonPath('token.engine', $which)->json('desk');
        $this->assertSame([2, 0, 'daily_limit'], [$status($engine)['published_today'], $status($engine)['remaining_today'], $status($engine)['publish_block']]);
        $this->assertSame([0, 2, null, null], [$status($other)['published_today'], $status($other)['remaining_today'], $status($other)['publish_block'], $status($other)['next_publish_after']]);
        $this->publish($other)->assertOk();
        // The pause between two stories is counted for each of them too.
        config(['newsroom_api.daily_limit' => 30]);
        $this->travel(10)->minutes();
        config(['newsroom_api.min_gap_seconds' => 300]);
        $this->publish($engine)->assertOk();
        $this->publish($engine)->assertStatus(429)->assertJsonPath('error.code', 'min_gap');
        $this->publish($other)->assertOk();
    }

    #[DataProvider('engines')]
    public function test_the_changes_and_notes_of_one_engine_take_no_place_from_the_other(string $engine): void
    {
        $other = self::other($engine);
        config(['newsroom_api.change_daily_limit' => 1, 'newsroom_api.correction_daily_limit' => 1, 'newsroom_api.retraction_daily_limit' => 1, 'newsroom_api.restore_daily_limit' => 1]);
        $stories = [$engine => [$this->live($engine), $this->live($engine)], $other => [$this->live($other), $this->live($other)]];
        $note = fn (string $which, int $story, string $type = 'update') => $this->api('POST', '/stories/'.$stories[$which][$story]->id.'/corrections', ['type' => $type, 'note' => 'A note of this desk that is long enough.'], $this->keys[$which]['publish']);
        $restore = fn (string $which) => $this->api('POST', '/stories/'.$stories[$which][1]->id.'/restore', ['revision_id' => $stories[$which][1]->revisions()->orderByDesc('id')->firstOrFail()->id], $this->keys[$which]['publish']);
        $left = fn (string $which) => $this->api('GET', '/status', [], $this->keys[$which]['publish'])->json('desk.changes_remaining_today');

        $this->publish($engine, $this->changeOf($stories[$engine][0]))->assertOk();
        $this->publish($engine, $this->changeOf($stories[$engine][0], 2))->assertStatus(429)->assertJsonPath('error.code', 'change_daily_limit');
        $this->assertSame([0, 1], [$left($engine), $left($other)]);
        $restore($engine)->assertOk();
        $restore($engine)->assertStatus(429)->assertJsonPath('error.code', 'restore_daily_limit');
        // The note of a change is no separate note, for either engine.
        $note($engine, 0)->assertCreated();
        $note($engine, 0)->assertStatus(429)->assertJsonPath('error.code', 'correction_daily_limit');
        $note($engine, 1, 'retraction')->assertCreated();
        $this->desk($engine)->resume();
        $note($engine, 0, 'retraction')->assertStatus(429)->assertJsonPath('error.code', 'retraction_daily_limit');

        $restore($other)->assertOk();
        $restore($other)->assertStatus(429)->assertJsonPath('error.code', 'restore_daily_limit');
        $this->publish($other, $this->changeOf($stories[$other][0]))->assertOk();
        $note($other, 0)->assertCreated();
        $note($other, 0)->assertStatus(429)->assertJsonPath('error.code', 'correction_daily_limit');
        $note($other, 1, 'retraction')->assertCreated();
        $restore($other)->assertStatus(423);
    }

    #[DataProvider('engines')]
    public function test_the_covers_of_one_engine_take_no_place_from_the_other(string $engine): void
    {
        config(['newsroom_api.cover_daily_limit' => 1]);
        $other = self::other($engine);
        $stories = [$engine => $this->live($engine), $other => $this->live($other)];
        $this->proposal($stories[$engine], $engine, ['status' => 'attached', 'attached_at' => now()]);
        $attach = fn (string $which) => $this->api('POST', '/stories/'.$stories[$which]->id.'/cover', ['proposal_id' => $this->proposal($stories[$which], $which)->id], $this->keys[$which]['publish']);
        $attach($engine)->assertStatus(429)->assertJsonPath('error.code', 'cover_daily_limit');
        // Not kept back by the limit: it is the made-up picture of this test that nobody approved.
        $attach($other)->assertConflict()->assertJsonPath('error.code', 'cover_changed');
        $this->assertSame([0, 1], [$this->desk($engine)->refusals('cover'), $this->desk($other)->refusals('cover')]);
        $this->desk($other)->pause('test');
        $attach($other)->assertStatus(423);
        $attach($engine)->assertStatus(429);
    }

    private function proposal(Article $article, string $engine, array $more = []): NewsroomCoverProposal
    {
        $id = fn (string $role) => NewsroomToken::findBySecret($this->keys[$engine][$role])?->id;
        $media = Media::query()->firstOrCreate(['original_name' => 'made-up.jpg'], ['uuid' => (string) Str::uuid(), 'status' => 'staging', 'mime' => 'image/jpeg', 'size' => 1, 'width' => 1600, 'height' => 900, 'sha256' => str_repeat('0', 64), 'uploaded_by' => $this->desk->id, 'alt' => 'A made-up picture']);

        return NewsroomCoverProposal::query()->create($more + ['article_id' => $article->id, 'media_id' => $media->id, 'newsroom_token_id' => $id('research'), 'verified_by_token_id' => $id('verify'),
            'status' => 'verified', 'content_hash' => str_repeat('a', 64), 'story_revision' => $article->revision]);
    }

    // S10: each engine in its own field.

    #[DataProvider('engines')]
    public function test_every_door_is_closed_for_the_keys_of_the_other_engine(string $engine): void
    {
        $theirs = $this->keys[self::other($engine)];
        $open = (int) $this->api('POST', '/packages', $this->package($engine), $this->keys[$engine]['research'])->assertCreated()->json('package.id');
        $ready = $this->checked($engine);
        $story = $this->live($engine);
        $strange = $this->live(self::other($engine));
        $proposal = $this->proposal($story, $engine, ['status' => 'submitted']);
        $before = [NewsroomPackage::query()->count(), $story->fresh()->revision, AuditLog::query()->where('event', 'newsroom.forbidden')->count()];

        $doors = [
            'hand in' => ['/packages', $this->package($engine), 'research'],
            'change' => ['/packages', $this->package($engine, $this->changeOf($story)), 'research'],
            // The section of the package alone does not open a story of the other engine, and the other way round.
            'change, own section' => ['/packages', $this->package(self::other($engine), $this->changeOf($story)), 'research'],
            'change, own story' => ['/packages', $this->package($engine, $this->changeOf($strange)), 'research'],
            'withdraw' => ['/packages/'.$open.'/withdraw', ['reason' => 'not wanted'], 'research'],
            'verify' => ['/packages/'.$open.'/verification', ['verdict' => 'fail', 'unsupported_statements' => [], 'content_hash' => NewsroomPackage::query()->findOrFail($open)->content_hash], 'verify'],
            'publish' => ['/packages/'.$ready.'/publish', [], 'publish'],
            'correct' => ['/stories/'.$story->id.'/corrections', ['type' => 'update', 'note' => self::NOTE], 'publish'],
            'retract' => ['/stories/'.$story->id.'/corrections', ['type' => 'retraction', 'note' => self::NOTE], 'publish'],
            'take down' => ['/stories/'.$story->id.'/unpublish', ['reason' => 'taken down for a reason'], 'publish'],
            'restore' => ['/stories/'.$story->id.'/restore', ['revision_id' => $story->revisions()->firstOrFail()->id], 'publish'],
            'propose a cover' => ['/stories/'.$story->id.'/cover-proposals', ['file_url' => 'https://commons.wikimedia.org/wiki/File:A.jpg', 'alt' => 'A picture'], 'research'],
            'check a cover' => ['/cover-proposals/'.$proposal->id.'/verification', ['verdict' => 'fail', 'problems' => [], 'content_hash' => $proposal->content_hash], 'verify'],
            'put a cover on' => ['/stories/'.$story->id.'/cover', ['proposal_id' => $proposal->id], 'publish'],
            'draw a cover' => ['/media/cover', ['headline' => 'A headline that is long enough', 'desk' => $engine === 'football' ? 'football' : 'nigeria'], 'research'],
        ];
        foreach ($doors as $door => [$path, $data, $role]) {
            $answer = $this->api('POST', $path, $data, $theirs[$role]);
            $this->assertSame([403, 'other_engine'], [$answer->status(), $answer->json('error.code')], $door.': '.$answer->getContent());
        }
        $this->assertSame([$before[0], $before[1], $before[2] + count($doors)], [NewsroomPackage::query()->count(), $story->fresh()->revision, AuditLog::query()->where('event', 'newsroom.forbidden')->count()]);
        $this->assertSame('other_engine', AuditLog::query()->where('event', 'newsroom.forbidden')->latest('id')->first()->context['reason'] ?? null);
        // The trial run says the same and writes nothing down.
        $this->api('POST', '/packages/check', $this->package($engine), $theirs['research'])->assertForbidden()->assertJsonPath('error.code', 'other_engine');
        $this->assertSame($before[2] + count($doors), AuditLog::query()->where('event', 'newsroom.forbidden')->count());
        $this->assertSame([NewsroomPackage::SUBMITTED, NewsroomPackage::VERIFIED, 'submitted'], [NewsroomPackage::query()->findOrFail($open)->status, NewsroomPackage::query()->findOrFail($ready)->status, $proposal->fresh()->status]);
        $this->assertSame([0, 0, 0], [$this->desk('news')->refusals(), $this->desk('football')->refusals(), Correction::query()->count()]);

        // Its own keys go through all of them.
        $mine = $this->keys[$engine];
        $this->api('POST', '/packages/check', $this->package($engine), $mine['research'])->assertOk()->assertJsonPath('ok', true);
        $this->api('POST', '/media/cover', $doors['draw a cover'][1], $mine['research'])->assertSuccessful();
        $this->api('POST', $doors['withdraw'][0], $doors['withdraw'][1], $mine['research'])->assertOk();
        $this->api('POST', $doors['publish'][0], [], $mine['publish'])->assertOk();
        $this->api('POST', $doors['check a cover'][0], $doors['check a cover'][1], $mine['verify'])->assertOk();
        $this->api('POST', $doors['correct'][0], $doors['correct'][1], $mine['publish'])->assertCreated();
        $this->api('POST', $doors['take down'][0], $doors['take down'][1], $mine['publish'])->assertOk();
    }

    public function test_a_story_belongs_to_the_engine_of_the_section_it_stands_in_now(): void
    {
        // The second one tells of a match in plain words: a text that may be about a transfer would wait for the owner once it stands in football.
        [$football, $news] = [$this->live('football'), $this->live('news', ['headline' => 'Central Bank of Nigeria wins the league match with an early goal',
            'summary' => 'The team of the central bank won the match in Abuja, and the coach was pleased with the goal and with his players.'])];
        $note = fn (Article $a, string $engine) => $this->api('POST', '/stories/'.$a->id.'/corrections', ['type' => 'update', 'note' => self::NOTE], $this->keys[$engine]['publish'])->status();
        $restore = fn (Article $a, string $engine) => $this->api('POST', '/stories/'.$a->id.'/restore', ['revision_id' => $a->revisions()->orderByDesc('id')->firstOrFail()->id], $this->keys[$engine]['publish']);
        $ready = $this->checked('football', $this->changeOf($football));
        // The database alone moves them, so that no edit of a person stands in the way.
        $football->forceFill(['category_id' => $news->category_id])->saveQuietly();
        $news->forceFill(['category_id' => Category::query()->where('slug', 'transfer-mirror')->sole()->id])->saveQuietly();
        // No engine brings a story back into the other's section, or out of its own, with an older version.
        foreach ([[$football, 'news'], [$news, 'football']] as [$moved, $engine]) {
            $restore($moved, $engine)->assertForbidden()->assertJsonPath('error.code', 'other_engine');
            $restore($moved, self::other($engine))->assertForbidden();
        }
        $this->assertSame([201, 403, 201, 403], [$note($football, 'news'), $note($football, 'football'), $note($news, 'football'), $note($news, 'news')]);
        // A change that was ready for the old place goes out from neither.
        foreach (['football', 'news'] as $engine) {
            $this->api('POST', '/packages/'.$ready.'/publish', [], $this->keys[$engine]['publish'])->assertForbidden()->assertJsonPath('error.code', 'other_engine');
        }
    }

    public function test_a_key_of_neither_engine_works_as_before_but_not_in_football(): void
    {
        $names = ['Football-pc', 'my-football-pc', 'footballpc', 'another-pc'];
        foreach ($names as $name) {
            [, $secret] = NewsroomToken::issue($name, ['stories:submit', 'media:submit', 'stories:read'], 90);
            $this->api('POST', '/packages', $this->package('news'), $secret)->assertCreated();
            $this->api('POST', '/packages', $this->package('football'), $secret)->assertForbidden()->assertJsonPath('error.code', 'other_engine');
            $this->api('GET', '/status', [], $secret)->assertJsonPath('token.engine', 'news');
        }
        // Every key with football's beginning is football's, also the one of the next renewal.
        [, $renewed] = NewsroomToken::issue('football-research-20270328', ['stories:submit', 'media:submit', 'stories:read'], 90);
        $this->api('POST', '/packages', $this->package('football'), $renewed)->assertCreated();
        $this->api('POST', '/packages', $this->package('news'), $renewed)->assertForbidden();
    }

    public function test_a_key_that_fits_both_engines_has_the_rights_of_neither(): void
    {
        $this->apart('research');
        foreach (['news', 'football'] as $engine) {
            foreach (['/packages', '/packages/check'] as $path) {
                $this->api('POST', $path, $this->package($engine), $this->keys['news']['research'])->assertForbidden()->assertJsonPath('error.code', 'engine_unclear');
            }
        }
        $this->api('POST', '/media/cover', ['headline' => 'A headline that is long enough', 'desk' => 'nigeria'], $this->keys['news']['research'])->assertForbidden()->assertJsonPath('error.code', 'engine_unclear');
        $this->api('POST', '/media', ['file_url' => 'https://commons.wikimedia.org/wiki/File:A.jpg', 'alt' => 'A picture'], $this->keys['news']['research'])->assertForbidden()->assertJsonPath('error.code', 'engine_unclear');
        $this->api('GET', '/status', [], $this->keys['news']['research'])->assertOk()->assertJsonPath('token.engine', null);
        $this->assertSame([0, 0], [NewsroomPackage::query()->count(), Media::query()->count()]);
        $this->assertSame('engine_unclear', AuditLog::query()->where('event', 'newsroom.forbidden')->latest('id')->first()->context['reason'] ?? null);
    }

    public function test_the_list_of_stories_without_a_picture_holds_only_what_the_engine_may_change(): void
    {
        [$football, $news] = [$this->live('football'), $this->live('news')];
        $list = fn (string $engine) => array_column($this->api('GET', '/stories/uncovered', [], $this->keys[$engine]['research'])->assertOk()->json('stories'), 'id');
        $this->assertSame([[$football->id], [$news->id]], [$list('football'), $list('news')]);
        // The list that both need for the search for duplicates stays whole.
        $this->assertCount(2, $this->api('GET', '/stories', [], $this->keys['football']['research'])->json('stories'));
        $this->apart('');
        $this->assertEqualsCanonicalizing([$football->id, $news->id], $list('football'));
    }

    public function test_without_the_beginning_of_footballs_keys_everything_is_as_before(): void
    {
        $this->apart('');
        // An address and a key for the office page alone change nothing here.
        config(['news_engine.football.url' => 'http://engine.test:8053', 'news_engine.football.key' => 'k', 'newsroom_api.daily_limit' => 2, 'newsroom_api.correction_daily_limit' => 1, 'newsroom_api.restore_daily_limit' => 1]);
        $mixed = $this->checked('football', by: 'news');
        $this->api('POST', '/packages/'.$mixed.'/publish', [], $this->keys['football']['publish'])->assertOk();
        $this->publish('news')->assertOk();
        $this->publish('football')->assertStatus(429)->assertJsonPath('error.code', 'daily_limit');
        $this->assertArrayNotHasKey('engine', $this->api('GET', '/status', [], $this->keys['football']['research'])->assertJsonPath('desk.published_today', 2)->json('token'));
        [$first, $second] = Article::query()->orderBy('id')->get()->all();
        foreach (['corrections' => ['type' => 'update', 'note' => self::NOTE], 'restore' => null] as $what => $data) {
            $send = fn (Article $a, string $engine) => $this->api('POST', '/stories/'.$a->id.'/'.$what, $data ?? ['revision_id' => $a->revisions()->orderByDesc('id')->firstOrFail()->id], $this->keys[$engine]['publish']);
            if ($what === 'restore') {
                Correction::query()->delete();
            }
            $send($first, 'news')->assertSuccessful();
            $send($second, 'football')->assertStatus(429);
        }
        $this->refuse('football', 'submit');
        $this->refuse('news', 'submit');
        $this->assertSame([2, 2], [$this->desk('football')->refusals('submit'), app(NewsroomDesk::class)->refusals('submit')]);
        $this->desk('football')->pause('a reason');
        $this->assertSame('a reason', app(NewsroomDesk::class)->pausedReason());
        $this->api('POST', '/stories/'.$first->id.'/corrections', ['type' => 'update', 'note' => self::NOTE], $this->keys['news']['publish'])->assertStatus(423)->assertJsonPath('error.message', 'The automated newsroom is paused: a reason');
        $this->assertArrayNotHasKey('engine', AuditLog::query()->where('event', 'newsroom.paused')->sole()->context);
        $page = $this->signIn($this->staff(Role::Owner))->get(route('admin.newsroom-desk.index'))->assertOk()->assertSee('The automated newsroom paused itself: a reason')->assertSee('token: football-research-20261228');
        foreach (['The football engine', 'Live newsroom', 'live newsroom', 'from: ', 'for each of them'] as $word) {
            $page->assertDontSee($word);
        }
    }

    // S11 and the owner's page.

    public function test_the_page_of_the_automated_newsroom_says_which_engine_a_package_came_from(): void
    {
        $football = $this->live('football');
        $this->live('news');
        $this->publish('news')->assertOk();
        $row = '~<td>(\d+)</td>(?:(?!</tr>).)*?from: ([^<]+?) *<~s';
        $owner = $this->signIn($this->staff(Role::Owner));
        $page = (string) $owner->get(route('admin.newsroom-desk.index'))->assertOk()->getContent();
        preg_match_all($row, $page, $found);
        $ids = NewsroomPackage::query()->orderByDesc('id')->pluck('article_id', 'id');
        $this->assertSame($ids->map(fn ($article) => $article === $football->id ? 'Football engine' : 'Live newsroom')->all(), array_combine(array_map(intval(...), $found[1]), $found[2]));
        $this->assertStringContainsString('token: football-research-20261228', $page);
        $this->assertMatchesRegularExpression('~Stories today</dt><dd>Live newsroom: 2 of 30<br>Football engine: 1 of 30</dd>~', $page);
    }

    public function test_the_owner_sees_and_ends_the_pause_of_each_engine(): void
    {
        $this->desk('football')->pause('reason one');
        $owner = $this->signIn($this->staff(Role::Owner));
        // Every page of the office says it, and names the engine.
        $owner->get(route('admin.dashboard'))->assertOk()->assertSee('The football engine paused itself: reason one')->assertDontSee('The live newsroom paused itself');
        $page = $owner->get(route('admin.newsroom-desk.index'))->assertOk()->assertSee('Resume the football engine')->assertDontSee('Resume the live newsroom');
        $page->assertSee('<input type="hidden" name="engine" value="football">', false);
        $this->desk('news')->pause('reason two');
        $owner->get(route('admin.newsroom-desk.index'))->assertSee('Resume the football engine')->assertSee('Resume the live newsroom')->assertSee('The live newsroom paused itself: reason two');
        $owner->post(route('admin.newsroom-desk.resume'), ['engine' => 'other'])->assertSessionHasErrors('engine');
        $owner->post(route('admin.newsroom-desk.resume'), ['engine' => 'football'])->assertSessionHas('message', 'The football engine may publish again.');
        $this->assertSame([null, 'reason two'], [$this->desk('football')->pausedReason(), $this->desk('news')->pausedReason()]);
        $this->assertSame('football', AuditLog::query()->where('event', 'newsroom.resumed')->sole()->context['engine']);
        // On the server's command line: without a name the live newsroom, and it says when football still stands.
        $this->desk('football')->pause('reason three');
        $this->artisan('newsroom:resume')->expectsOutputToContain('The live newsroom is resumed')->expectsOutputToContain('The football engine is still paused')->assertSuccessful();
        $this->assertSame([null, 'reason three'], [$this->desk('news')->pausedReason(), $this->desk('football')->pausedReason()]);
        $this->artisan('newsroom:resume football')->expectsOutputToContain('The football engine is resumed')->assertSuccessful();
        $this->assertNull($this->desk('football')->pausedReason());
        $this->artisan('newsroom:resume other')->assertFailed();
    }

    // T1: the site itself holds football back until the owner says yes.

    /** What the office writes down when the owner presses Publish for this text on the football page. */
    private function ownerReads(array $package, array $change = [], string $engine = 'football', ?Media $picture = null): void
    {
        $read = PackageRules::validate(array_diff_key($package, ['change' => 1]) + ($change === [] ? array_intersect_key($package, ['change' => 1]) : []));
        app(AuditLogger::class)->record('news_engine.wish', 'Football engine', ['engine' => $engine, 'story' => 12, 'what' => 'send', 'seen' => TransferProof::seen(($change === [] ? [] : ['change' => $change]) + $read)]
            + ($picture === null ? [] : ['picture' => TransferProof::pictureSeen($picture)]));
    }

    /** @return array{Article, array<string, mixed>} a football story on the site, and its text */
    private function football(): array
    {
        AskFirst::keep(false);
        $story = $this->live('football');
        AskFirst::keep(true);

        // The text as it was handed in: the made-up sources carry the time, so one built again can be another text.
        $kept = NewsroomPackage::query()->where('article_id', $story->id)->latest('id')->firstOrFail()->payload;

        return [$story, array_intersect_key($kept, $this->package('football'))];
    }

    public function test_the_site_asks_until_the_owner_switches_it_off_whatever_the_setting_holds(): void
    {
        Setting::query()->whereKey(AskFirst::SETTING)->delete();
        $check = fn (string $engine) => $this->api('POST', '/packages/check', $this->package($engine), $this->keys[$engine]['research'])->assertOk();
        $this->assertTrue(AskFirst::on());
        $check('football')->assertJsonPath('ok', false);
        foreach ([null, '', '0', 'false', 'off', 0, [], 'x', true] as $damaged) {
            Setting::put(AskFirst::SETTING, $damaged);
            $this->assertTrue(AskFirst::on(), (string) json_encode($damaged));
        }
        $check('football')->assertJsonPath('ok', false);
        AskFirst::keep(false);
        $this->assertFalse(AskFirst::on());
        $this->assertArrayNotHasKey('waits_for', $check('football')->assertJsonPath('ok', true)->json());
        AskFirst::keep(true);
        $this->assertArrayNotHasKey('waits_for', $check('news')->assertJsonPath('ok', true)->json());
        // Before football has keys of its own there is nothing to tell its stories by.
        $this->apart('');
        $check('football')->assertJsonPath('ok', true);
    }

    public function test_a_football_story_goes_out_only_with_the_owners_yes_to_this_text(): void
    {
        AskFirst::keep(true);
        config(['newsroom_api.refusals_to_pause' => 2]);
        $p = $this->package('football');
        $send = fn (array $p) => $this->api('POST', '/packages', $p, $this->keys['football']['research']);
        $trial = $this->api('POST', '/packages/check', $p, $this->keys['football']['research'])->assertOk()->assertJsonPath('ok', false)->assertJsonPath('waits_for', 'owner_yes');
        $this->assertSame(['G3'], array_keys(array_filter($trial->json('gates'), fn (array $gate) => ! $gate['pass'])));
        $this->assertMatchesRegularExpression('/^owner_yes: .+; without that the owner must say yes to this text first$/', $trial->json('gates.G3.reasons.0'));
        foreach ([1, 2, 3] as $again) {
            $send($p)->assertUnprocessable()->assertJsonPath('waits_for', 'owner_yes')->assertJsonPath('package.status', 'refused');
        }
        $this->assertSame([0, null], [$this->desk('football')->refusals(), $this->desk('football')->pausedReason()]);
        // A yes on the page of the other engine, or to another text, opens nothing.
        $this->ownerReads($p, engine: 'news');
        $this->ownerReads(['headline' => 'Central Bank of Nigeria wins the cup final with an early goal'] + $p);
        $send($p)->assertUnprocessable();
        $this->ownerReads($p);
        $this->api('POST', '/packages/check', $p, $this->keys['football']['research'])->assertJsonPath('ok', true);
        $id = (int) $send($p)->assertCreated()->json('package.id');
        $this->pass($id, $this->keys['football']['verify'])->assertOk();
        $this->api('POST', '/packages/'.$id.'/publish', [], $this->keys['football']['publish'])->assertOk();
        // One yes, one story.
        $send($p)->assertUnprocessable()->assertJsonPath('waits_for', 'owner_yes');
    }

    public function test_the_switch_counts_at_publication_too(): void
    {
        config(['newsroom_api.refusals_to_pause' => 1]);
        $id = $this->checked('football');
        AskFirst::keep(true);
        $this->api('POST', '/packages/'.$id.'/publish', [], $this->keys['football']['publish'])->assertUnprocessable()->assertJsonPath('waits_for', 'owner_yes');
        $this->assertNull($this->desk('football')->pausedReason());
        $this->publish('news')->assertOk();
        $this->assertSame(1, Article::query()->count());
    }

    public function test_a_football_story_waits_whoever_handed_it_in(): void
    {
        $this->freezeSecond(); // the made-up sources carry the time, and that is part of the text
        config(['newsroom_api.refusals_to_pause' => 1]);
        $publish = fn (int $id, string $secret) => $this->api('POST', '/packages/'.$id.'/publish', [], $secret);
        // Handed in by the live newsroom's key while there was one newsroom, open when football gets keys of its own.
        $this->apart('');
        [$old, $open] = [$this->checked('football', by: 'news'), $this->checked('football', by: 'news')];
        AskFirst::keep(true);
        $this->ownerReads($this->package('football'), engine: 'news');
        $this->apart();
        $publish($old, $this->keys['football']['publish'])->assertUnprocessable()->assertJsonPath('waits_for', 'owner_yes');
        // His yes belongs to the football engine, so football hands the story in itself.
        $this->ownerReads($this->package('football'));
        $publish($open, $this->keys['football']['publish'])->assertUnprocessable();
        $this->assertNull($this->desk('football')->pausedReason());
        $this->publish('football')->assertOk();

        // The beginning of football's keys is changed while a story is open.
        AskFirst::keep(false);
        $open = $this->checked('football');
        AskFirst::keep(true);
        $this->apart('ball-');
        [, $new] = NewsroomToken::issue('ball-publish', ['stories:publish', 'stories:read'], 90);
        $publish($open, $new)->assertUnprocessable()->assertJsonPath('waits_for', 'owner_yes');

        // The name of the key fits both engines.
        $this->apart('');
        $package = NewsroomPackage::query()->findOrFail($this->checked('football', by: 'news'));
        $passes = fn () => app(EditorialGates::class)->publicationReport($package, 999999)['gates']['G3']['pass'];
        $this->assertTrue($passes(), 'one newsroom');
        $this->apart('research');
        $this->assertFalse($passes());
        $this->assertSame(1, Article::query()->count());
    }

    private function picture(string $licence = 'CC BY 4.0', array $change = []): Media
    {
        return Media::query()->create($change + ['uuid' => (string) Str::uuid(), 'status' => Media::APPROVED, 'original_name' => 'x.jpg', 'mime' => 'image/jpeg', 'size' => 10, 'width' => 1600, 'height' => 900, 'sha256' => hash('sha256', Str::random()),
            'alt' => 'A player in a green shirt', 'caption' => 'A player at training.', 'credit' => 'Photo: A Tester', 'license' => $licence, 'source_url' => 'https://commons.wikimedia.org/wiki/File:X.jpg', 'scan_status' => 'clean', 'uploaded_by' => $this->desk->id]);
    }

    public function test_only_the_picture_he_saw_goes_out_with_his_yes(): void
    {
        $this->freezeSecond();
        AskFirst::keep(true);
        [$photo, $other, $graphic] = [$this->picture(), $this->picture(), $this->picture(DrawnCovers::GRAPHIC)];
        $p = $this->package('football');
        $why = fn (?Media $with) => implode(' ', (array) $this->api('POST', '/packages/check', ['image_media_id' => $with?->id] + $p, $this->keys['football']['research'])->assertOk()->json('gates.G3.reasons'));
        $wrong = 'owner_yes: the picture with this story is not one the owner saw with his yes; without that the owner must say yes to this text first';

        // A page that showed no picture: he has read no caption and seen no graphic, so none of them goes out with that yes.
        $this->ownerReads($p);
        $this->assertSame(['', $wrong, $wrong], [$why(null), $why($photo), $why($graphic)]);
        // Nor does a graphic whose licence somebody changed in the library, to that of a photo or to that of our own drawing.
        $graphic->forceFill(['license' => 'CC BY 4.0'])->save();
        $this->assertSame($wrong, $why($graphic));
        $graphic->forceFill(['license' => StoryCover::LICENCE, 'source_url' => null, 'mime' => 'image/png', 'alt' => StoryCover::alt('football'), 'caption' => null, 'credit' => 'The Naija Mirror'])->save();
        $this->assertSame($wrong, $why($graphic));
        $graphic = $this->picture(DrawnCovers::GRAPHIC);
        $this->api('POST', '/packages', ['image_media_id' => $graphic->id] + $p, $this->keys['football']['research'])->assertUnprocessable()->assertJsonPath('waits_for', 'owner_yes');

        // The page showed one: that one or none.
        $this->ownerReads($p, picture: $graphic);
        $this->assertSame(['', '', $wrong], [$why(null), $why($graphic), $why($photo)]);
        $this->ownerReads($p, picture: $photo);
        $this->assertSame(['', $wrong, $wrong], [$why($photo), $why($other), $why($graphic)]);
        foreach (['alt' => 'Another player', 'caption' => null, 'credit' => 'Photo: Somebody Else'] as $field => $value) {
            $was = $photo->getAttribute($field);
            $photo->forceFill([$field => $value])->save();
            $this->assertSame($wrong, $why($photo), $field);
            $photo->forceFill([$field => $was])->save();
        }
        $this->assertSame('', $why($photo));

        // At publication too.
        $id = $this->checked('football', ['image_media_id' => $photo->id]);
        $photo->forceFill(['credit' => 'Photo: Somebody Else'])->save();
        $this->api('POST', '/packages/'.$id.'/publish', [], $this->keys['football']['publish'])->assertUnprocessable()->assertJsonPath('waits_for', 'owner_yes');
        // Without the switch nothing of this story needs his yes, so nothing is asked about its picture.
        AskFirst::keep(false);
        $this->assertSame(['', ''], [$why($other), $why($graphic)]);
    }

    public function test_with_a_yes_without_a_picture_only_the_sites_own_cover_of_that_headline_goes_out(): void
    {
        $this->freezeSecond();
        AskFirst::keep(true);
        $p = $this->package('football');
        $this->ownerReads($p);
        $draw = fn (string $headline) => Media::query()->findOrFail((int) $this->api('POST', '/media/cover', ['headline' => $headline, 'desk' => 'football'], $this->keys['football']['research'])->assertSuccessful()->json('media.id'));
        $why = fn (Media $with) => implode(' ', (array) $this->api('POST', '/packages/check', ['image_media_id' => $with->id] + $p, $this->keys['football']['research'])->assertOk()->json('gates.G3.reasons'));
        $wrong = 'owner_yes: the picture with this story is not one the owner saw with his yes; without that the owner must say yes to this text first';
        $right = $draw($p['headline']);
        $this->assertSame('', $why($right));
        // The headline is drawn into the picture that link previews show, so another one is a text he has not read.
        $this->assertSame($wrong, $why($draw('Central Bank of Nigeria loses the cup final with a late goal')));
        // The right headline under the sign of another desk.
        $nigeria = Media::query()->findOrFail((int) $this->api('POST', '/media/cover', ['headline' => $p['headline'], 'desk' => 'nigeria'], $this->keys['news']['research'])->assertSuccessful()->json('media.id'));
        $this->assertSame($wrong, $why($nigeria));
        // Its words were changed in the library.
        foreach (['alt' => 'Another text', 'caption' => 'The move is done.', 'credit' => 'Somebody Else'] as $field => $value) {
            $was = $right->getAttribute($field);
            $right->forceFill([$field => $value])->save();
            $this->assertSame($wrong, $why($right), $field);
            $right->forceFill([$field => $was])->save();
        }
        $this->publish('football', ['image_media_id' => $right->id])->assertOk();
        $this->assertSame($right->id, (int) Article::query()->sole()->lead_media_id);
    }

    public function test_one_drawing_that_serves_two_headlines_is_known_for_both(): void
    {
        // The same picture is stored once. Two texts can give the same one: here both are too long and are cut.
        $long = 'WWWWWWWW '.str_repeat('MMMMMMMM ', 60);
        [$user, $covers] = [$this->desk, app(DrawnCovers::class)];
        $one = $covers->make($long.'one', 'football', $user);
        $two = $covers->make($long.'two', 'football', $user);
        $this->assertSame([$one['media']->id, false], [$two['media']->id, $two['created']], 'the same picture');
        $covers->make($long.'two', 'football', $user);
        foreach (['one' => true, 'two' => true, 'three' => false] as $end => $known) {
            $this->assertSame($known, DrawnCovers::isCoverOf($one['media'], $long.$end, 'football'), $end);
        }
        $this->assertFalse(DrawnCovers::isCoverOf($one['media'], $long.'one', 'nigeria'));
        $this->assertSame(2, AuditLog::query()->where('event', 'newsroom.cover_drawn')->count());
    }

    public function test_words_of_a_photo_that_change_after_the_yes_bring_the_question_back(): void
    {
        $this->freezeSecond();
        AskFirst::keep(true);
        [$p, $photo] = [$this->package('football'), $this->picture()];
        $this->ownerReads($p, picture: $photo);
        $id = $this->checked('football', ['image_media_id' => $photo->id]);
        $photo->forceFill(['caption' => 'A player in the rain.'])->save();
        // The package has the words of the time it came in. It does not go out with them, nor with the new ones.
        $this->assertSame('A player at training.', NewsroomPackage::query()->findOrFail($id)->payload['cover']['caption']);
        $this->api('POST', '/packages/'.$id.'/publish', [], $this->keys['football']['publish'])->assertUnprocessable();
        $this->assertSame(0, Article::query()->count());
        // Handed in again it has the new words, and waits for a yes to those.
        $again = ['image_media_id' => $photo->id] + $p;
        $this->api('POST', '/packages', $again, $this->keys['football']['research'])->assertUnprocessable()->assertJsonPath('waits_for', 'owner_yes');
        $this->ownerReads($p, picture: $photo);
        $this->publish('football', ['image_media_id' => $photo->id])->assertOk();
    }

    public function test_a_note_does_not_ask_about_the_picture_the_story_has_already(): void
    {
        $this->freezeSecond();
        $graphic = $this->picture(DrawnCovers::GRAPHIC);
        $story = $this->live('football', ['image_media_id' => $graphic->id]);
        AskFirst::keep(true);
        $note = ['type' => 'editors_note', 'note' => self::NOTE];
        $this->ownerReads($this->package('football'), ['story' => $story->id] + $note);
        $this->api('POST', '/stories/'.$story->id.'/corrections', $note, $this->keys['football']['publish'])->assertCreated();
    }

    public function test_the_live_newsrooms_yes_says_nothing_about_a_picture(): void
    {
        // As before: its engine shows no picture on the page, and its yes covers the words alone.
        $this->apart('');
        [$p, $graphic] = [$this->package('football'), $this->picture(DrawnCovers::GRAPHIC)];
        $this->ownerReads($p, engine: 'news');
        $this->assertTrue(TransferProof::ownerSaidYes(PackageRules::validate(['image_media_id' => $graphic->id] + $p), $this->researchToken->id, null));
    }

    public function test_a_real_fault_beside_the_missing_yes_is_named_and_counts(): void
    {
        AskFirst::keep(true);
        $wrong = $this->package('football', ['headline' => 'Short']);
        foreach (['/packages/check', '/packages'] as $path) {
            $this->assertArrayNotHasKey('waits_for', $this->api('POST', $path, $wrong, $this->keys['football']['research'])->json());
        }
        $this->assertSame(1, $this->desk('football')->refusals('submit'));
    }

    public function test_a_change_of_a_football_story_needs_a_yes_to_the_change(): void
    {
        [$story, $p] = $this->football();
        $change = $this->changeOf($story) + $p;
        $send = fn () => $this->api('POST', '/packages', $change, $this->keys['football']['research']);
        $send()->assertUnprocessable()->assertJsonPath('waits_for', 'owner_yes');
        $this->ownerReads(array_diff_key($change, ['change' => 1]));
        $send()->assertUnprocessable();
        $this->ownerReads($change);
        $send()->assertCreated();
    }

    public function test_a_note_on_a_football_story_waits_for_a_yes_to_the_note(): void
    {
        [$story, $p] = $this->football();
        $note = fn (string $type, string $text = self::NOTE) => $this->api('POST', '/stories/'.$story->id.'/corrections', ['type' => $type, 'note' => $text], $this->keys['football']['publish']);
        foreach (['correction', 'clarification', 'update', 'editors_note'] as $type) {
            $note($type)->assertConflict()->assertJsonPath('error.code', 'owner_yes');
        }
        $this->assertSame([0, null, 0], [Correction::query()->count(), $this->desk('football')->pausedReason(), $this->desk('football')->refusals()]);
        $this->ownerReads($p, ['story' => $story->id, 'type' => 'editors_note', 'note' => self::NOTE]);
        $note('correction')->assertConflict();
        $note('editors_note', self::NOTE.' More.')->assertConflict();
        $note('editors_note')->assertCreated();
        // One yes, one note.
        $note('editors_note')->assertConflict();
        $this->assertSame(1, Correction::query()->count());
        $theirs = $this->live('news');
        $this->api('POST', '/stories/'.$theirs->id.'/corrections', ['type' => 'update', 'note' => self::NOTE], $this->keys['news']['publish'])->assertCreated();
        // Switched off, a note goes out by itself, but not one that tells of a transfer.
        AskFirst::keep(false);
        $note('update')->assertCreated();
        $transfer = 'The coach has joined Northgate Athletic from Harbour Rovers for a large fee.';
        $note('update', $transfer)->assertConflict()->assertJsonPath('error.code', 'owner_yes');
        // Also under a story that a person has moved here from the other engine's field.
        $theirs->forceFill(['category_id' => $story->category_id])->saveQuietly();
        $this->api('POST', '/stories/'.$theirs->id.'/corrections', ['type' => 'update', 'note' => $transfer], $this->keys['football']['publish'])->assertConflict()->assertJsonPath('error.code', 'owner_yes');
    }

    public function test_a_take_down_never_waits_and_only_its_public_note_is_held_back(): void
    {
        [$story] = $this->football();
        [$second, $p] = $this->football();
        [$third] = $this->football();
        $down = fn (Article $a, array $more = []) => $this->api('POST', '/stories/'.$a->id.'/unpublish', ['reason' => 'This story was wrong and is taken back.'] + $more, $this->keys['football']['publish'])->assertOk()->assertJsonPath('article.status', 'archived');
        $down($story)->assertJsonPath('desk_paused', false);
        $down($second, ['retraction' => true])->assertJsonPath('desk_paused', true)->assertJsonPath('retraction_filed', false);
        $this->assertSame(0, Correction::query()->count());
        $this->assertSame('owner_yes', AuditLog::query()->where('event', 'newsroom.retraction_not_filed')->sole()->context['reason']);
        $this->assertNull($this->desk('news')->pausedReason());
        // The same with a yes to the note, and while the engine stands still.
        $this->ownerReads($p, ['story' => $second->id, 'type' => 'retraction', 'note' => 'This story was wrong and is taken back.']);
        $this->assertArrayNotHasKey('retraction_filed', $down($second, ['retraction' => true])->json());
        $this->assertSame(1, Correction::query()->count());
        // A retraction by the way of the notes leaves the story on the site, so the engine stops until the owner looks.
        $this->desk('football')->resume();
        $this->api('POST', '/stories/'.$third->id.'/corrections', ['type' => 'retraction', 'note' => self::NOTE], $this->keys['football']['publish'])->assertConflict()->assertJsonPath('error.code', 'owner_yes');
        $this->assertStringContainsString('#'.$third->id, (string) $this->desk('football')->pausedReason());
    }

    public function test_an_older_version_and_another_picture_wait_too(): void
    {
        [$story] = $this->football();
        $before = $story->revision;
        $restore = fn () => $this->api('POST', '/stories/'.$story->id.'/restore', ['revision_id' => $story->revisions()->firstOrFail()->id], $this->keys['football']['publish']);
        $attach = fn () => $this->api('POST', '/stories/'.$story->id.'/cover', ['proposal_id' => $this->proposal($story, 'football')->id], $this->keys['football']['publish']);
        $restore()->assertConflict()->assertJsonPath('error.code', 'owner_yes');
        $attach()->assertConflict()->assertJsonPath('error.code', 'owner_yes');
        $this->assertSame([$before, 0], [$story->fresh()->revision, $this->desk('football')->refusals('cover')]);
        AskFirst::keep(false);
        $attach()->assertConflict()->assertJsonPath('error.code', 'cover_changed');
        // A story about a transfer is not put back by itself even then.
        $story->forceFill(['football_format' => 'transfer-radar', 'transfer_status' => 'interest'])->saveQuietly();
        $restore()->assertConflict()->assertJsonPath('error.code', 'owner_yes');
        $story->forceFill(['football_format' => null, 'transfer_status' => null])->saveQuietly();
        $restore()->assertOk();
    }

    // T4: the same news in both engines is nobody's fault.

    #[DataProvider('engines')]
    public function test_the_other_engines_story_is_no_refusal_that_counts(string $engine): void
    {
        config(['newsroom_api.gates.duplicate_days' => 7, 'newsroom_api.gates.duplicate_package_hours' => 48, 'newsroom_api.refusals_to_pause' => 1]);
        $other = self::other($engine);
        $send = fn (array $change = []) => $this->api('POST', '/packages', $this->package($engine, $change), $this->keys[$engine]['research'])->assertUnprocessable();
        // Their package is still open, and then their story is on the site.
        $theirs = $this->checked($other);
        $why = $send()->json('package.gates.submission.gates.duplicate.reasons');
        $this->assertSame(['looks like a duplicate of package #'.$theirs.', which is still open and belongs to the other engine'], $why);
        $this->api('POST', '/packages/'.$theirs.'/publish', [], $this->keys[$other]['publish'])->assertOk();
        $this->assertStringEndsWith(' and belongs to the other engine', $send()->json('package.gates.submission.gates.duplicate.reasons.0'));
        $this->assertSame([0, null], [$this->desk($engine)->refusals('submit'), $this->desk($engine)->pausedReason()]);
        // With a fault of its own it counts.
        $send(['headline' => 'Short']);
        $this->assertSame(1, $this->desk($engine)->refusals('submit'));
        $this->desk($engine)->resume();
        // So does its own story, and so does everything while the site has one newsroom.
        Article::query()->update(['category_id' => Category::query()->where('slug', $engine === 'football' ? 'transfer-mirror' : 'business')->sole()->id]);
        $this->assertStringEndsNotWith('other engine', $send()->json('package.gates.submission.gates.duplicate.reasons.0'));
        $this->assertSame(1, $this->desk($engine)->refusals('submit'));
    }

    // T5: a pause from the time of one newsroom.

    public function test_a_pause_from_before_the_two_engines_holds_for_football_until_it_is_ended_there(): void
    {
        $why = fn () => [$this->desk('news')->pausedReason(), $this->desk('football')->pausedReason()];
        $this->apart('');
        app(NewsroomDesk::class)->pause('an old reason');
        $this->apart();
        $this->assertSame(['an old reason', 'an old reason'], $why());
        $this->desk('news')->resume();
        $this->assertSame([null, 'an old reason'], $why());
        $this->desk('news')->pause('a new reason');
        $this->assertSame(['a new reason', 'an old reason'], $why());
        $this->assertTrue($this->desk('football')->resume());
        $this->assertSame(['a new reason', null], $why());
    }

    public function test_a_later_pause_of_the_live_newsroom_is_none_of_football(): void
    {
        $why = fn () => [$this->desk('news')->pausedReason(), $this->desk('football')->pausedReason()];
        $this->desk('news')->pause('a reason');
        $this->assertSame(['a reason', null], $why());
        // Back to one newsroom and to two again: what happened to the one holds for both.
        $this->apart('');
        app(NewsroomDesk::class)->resume();
        app(NewsroomDesk::class)->pause('another reason');
        $this->apart();
        $this->assertSame(['another reason', 'another reason'], $why());
        $this->desk('football')->resume();
        $this->assertSame(['another reason', null], $why());
    }

    public function test_an_empty_field_for_the_engine_means_the_live_newsroom(): void
    {
        $this->desk('news')->pause('a reason');
        $owner = $this->signIn($this->staff(Role::Owner));
        $owner->post(route('admin.newsroom-desk.resume'), ['engine' => ''])->assertSessionHas('message', 'The live newsroom may publish again.');
        $owner->post(route('admin.newsroom-desk.resume'))->assertSessionHas('message', 'The live newsroom was not paused.');
    }

    // T7: the keys on the command line.

    public function test_the_command_names_the_engine_of_a_key(): void
    {
        $run = function (array $with): string {
            Artisan::call('newsroom:token', $with);

            return Artisan::output();
        };
        $make = fn (string $name) => $run(['action' => 'create', 'name' => $name, '--role' => 'research']);
        $this->assertStringContainsString('It works for the football engine (Transfer Mirror only)', $make('football-research-20270328'));
        $this->assertStringContainsString('It works for the live newsroom (everything but Transfer Mirror)', $make('pc-research-20270328'));
        $near = $make('Football-research-20270329');
        $this->assertStringContainsString('It works for the live newsroom', $near);
        $this->assertStringContainsString('"Football-research-20270329" begins like NEWS_ENGINE_FOOTBALL_TOKEN_PREFIX ("football-") only when capital letters do not count', $near);
        // A key that is not there yet: MariaDB takes two names that differ only in capital letters for the same and refuses the second.
        $this->apart(name: 'server-pc');
        $this->assertStringContainsString('differs from NEWS_ENGINE_TOKEN_NAME ("server-pc") only in capital letters', $make('Server-PC'));
        $this->apart();
        $list = $run(['action' => 'list']);
        $this->assertMatchesRegularExpression('/football-research-20261228\s*\|\s*research\s*\|\s*football engine\s*\|/', $list);
        $this->assertMatchesRegularExpression('/research-pc\s*\|\s*research\s*\|\s*live newsroom\s*\|/', $list);
        $this->assertStringContainsString('"Football-research-20270329" begins like', $list);
        $this->apart('research');
        $this->assertStringContainsString('fits both engines', $run(['action' => 'list']));
        // As before while there is one newsroom.
        $this->apart('');
        $this->assertStringNotContainsString('It works for', $make('pc-research-20270330'));
        $this->assertStringNotContainsString('Engine', $run(['action' => 'list']));
    }

    public function test_with_plain_the_command_prints_the_secret_alone(): void
    {
        $output = new class extends BufferedOutput implements ConsoleOutputInterface
        {
            public BufferedOutput $errors;

            public function getErrorOutput(): OutputInterface
            {
                return $this->errors ??= new BufferedOutput;
            }

            public function setErrorOutput(OutputInterface $error): void {}

            public function section(): ConsoleSectionOutput
            {
                throw new \LogicException;
            }
        };
        Artisan::call('newsroom:token', ['action' => 'create', 'name' => 'Football-x', '--role' => 'research', '--plain' => true], $output);
        $this->assertMatchesRegularExpression('/^nmr_[A-Za-z0-9]{48}\r?\n$/', $output->fetch());
        $this->assertStringContainsString('"Football-x" begins like', $output->errors->fetch());
    }
}
