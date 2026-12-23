<?php

namespace Tests\Feature\Newsroom;

use App\Enums\Role;
use App\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The admin page of the news engine. SIMULATION: the engine's answers are Http::fake responses with the shape of its
 * real door; the real engine is used in a separate local run.
 */
class NewsEngineScreenTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'test-key-that-nobody-may-see-0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();
        config(['news_engine.url' => 'http://engine.test:8053', 'news_engine.key' => self::KEY]);
    }

    private function state(array $change = []): array
    {
        $now = now()->getTimestamp();

        return array_replace([
            'now' => $now, 'last_turn' => $now - 20, 'problems' => [], 'sources' => ['all' => 489, 'answering' => 458, 'off' => 0], 'reports_day' => 8594,
            'settings' => ['collect' => true, 'write' => true, 'photos' => true, 'drawn' => true, 'publish' => false, 'day' => 30, 'off' => ['old-one'], 'desks' => []],
            'site' => null,
            'ai' => ['asked' => 133, 'answered' => 99], 'backup' => ['at' => $now - 3600, 'ok' => true],
            'desks' => [['id' => 'nigeria', 'name' => 'Nigeria', 'on' => true, 'aim' => 9, 'most' => 12, 'chosen' => 4, 'finished' => 2],
                ['id' => 'igbo', 'name' => 'Igbo news', 'on' => false, 'aim' => 6, 'most' => 9, 'chosen' => 0, 'finished' => 0]],
            'waiting' => ['next' => 7, 'wait' => 300],
            'chosen' => [
                ['event' => 1073, 'title' => 'SSS frees two', 'desk' => 'movements', 'section' => 'politics', 'points' => 7.1, 'breaking' => false, 'outlets' => 4, 'chosen_at' => $now - 7200, 'state' => 'done',
                    'says' => 'Finished', 'note' => null, 'at' => $now - 600, 'headline' => 'SSS releases two IPOB suspects', 'summary' => 'x', 'cover' => 'design', 'wish' => null, 'site' => 'live', 'site_note' => null, 'url' => 'https://thenaijamirror.com/news/sss'],
                ['event' => 3556, 'title' => 'Budget <b>day</b>', 'desk' => 'igbo', 'section' => 'politics', 'points' => 5, 'breaking' => true, 'outlets' => 2, 'chosen_at' => $now - 7200, 'state' => 'failed',
                    'says' => 'Stopped', 'note' => 'still wrong after the last repair', 'at' => $now - 900, 'headline' => null, 'summary' => null, 'cover' => null, 'wish' => null, 'site' => 'refused', 'site_note' => 'The site: G3 too few outlets', 'url' => null]],
            'next' => [['event' => 50, 'title' => 'Court jails governor', 'desk' => 'nigeria', 'section' => 'politics', 'points' => 6.2, 'outlets' => 3, 'first' => $now - 3600, 'wish' => null]],
            'wait' => [['event' => 51, 'title' => 'One outlet only', 'desk' => 'nigeria', 'section' => 'politics', 'points' => 4, 'outlets' => 1, 'first' => $now - 3600, 'wish' => 'yes']],
        ], $change);
    }

    private function engine(array $more = []): void
    {
        Http::fake($more + ['engine.test:8053/v1/state' => fn () => Http::response($this->state()), 'engine.test:8053/*' => fn () => Http::response(['ok' => true])]);
    }

    public function test_only_the_owner_and_administrators_come_in(): void
    {
        $this->engine();
        $this->get(route('admin.news-engine.index'))->assertRedirect();
        foreach ([Role::Editor, Role::Author, Role::FactChecker] as $role) {
            $this->signIn($this->staff($role));
            $this->get(route('admin.news-engine.index'))->assertForbidden();
            $this->get(route('admin.news-engine.sources'))->assertForbidden();
            $this->get(route('admin.news-engine.story', 1073))->assertForbidden();
            $this->put(route('admin.news-engine.settings'), ['day' => 5])->assertForbidden();
            $this->post(route('admin.news-engine.wish', 1073), ['what' => 'no'])->assertForbidden();
            $this->post(route('admin.news-engine.source'), ['id' => 'a', 'on' => '0'])->assertForbidden();
        }
        Http::assertNothingSent();
    }

    public function test_the_page_shows_what_the_engine_does_and_never_its_key(): void
    {
        $this->engine();
        $this->signIn($this->staff(Role::Owner))->get(route('admin.news-engine.index'))->assertOk()
            ->assertSee('458 of 489')->assertSee('SSS releases two IPOB suspects')->assertSee('still wrong after the last repair')->assertSee('Court jails governor')
            ->assertSee('Budget &lt;b&gt;day&lt;/b&gt;', false)->assertDontSee('<b>day</b>', false)->assertDontSee(self::KEY);
        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer '.self::KEY));
    }

    public function test_publishing_is_shown_as_it_is_and_can_be_switched(): void
    {
        $this->engine();
        $this->signIn($this->staff(Role::Owner))->get(route('admin.news-engine.index'))->assertOk()->assertSee('Publishing is off')
            ->assertSee('On the site')->assertSee('https://thenaijamirror.com/news/sss')->assertSee('G3 too few outlets')->assertSee('Publish finished stories');
        $this->put(route('admin.news-engine.settings'), ['publish' => '1', 'day' => 12])->assertRedirect()->assertSessionHasNoErrors();
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r->data() === ['publish' => true, 'day' => 12]);
        $state = $this->state();
        $state['settings']['publish'] = true;
        $state['site'] = ['ok' => true, 'note' => 'the automated newsroom is paused on the site'];
        $state['chosen'][0]['url'] = 'javascript:alert(1)';
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['*' => Http::response($state)]);
        $this->get(route('admin.news-engine.index'))->assertOk()->assertSee('Publishing is on')->assertSee('paused on the site')->assertDontSee('href="javascript:', false);
    }

    public function test_updates_and_corrections_have_a_switch_and_are_shown(): void
    {
        $this->engine();
        $owner = $this->signIn($this->staff(Role::Owner));
        // An engine that does not know this switch yet would refuse it, so it is not offered.
        $owner->get(route('admin.news-engine.index'))->assertOk()->assertDontSee('name="follow"', false);
        $this->put(route('admin.news-engine.settings'), ['follow' => '0', 'day' => 12])->assertSessionHasNoErrors();
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r->data() === ['follow' => false, 'day' => 12]);
        $state = $this->state();
        $state['settings']['follow'] = true;
        $state['chosen'][0]['changes'] = 2;
        $story = ['event' => 1073, 'title' => 'SSS frees two', 'desk' => 'movements', 'section' => 'politics', 'points' => 7.1, 'why' => [], 'state' => 'done', 'note' => null, 'chosen_at' => 1, 'at' => 1,
            'package' => null, 'cover' => null, 'problems' => [], 'removed' => [], 'writer' => null, 'checker' => null, 'repairs' => 0, 'reports' => [],
            'changes' => [['kind' => 'correction', 'says' => 'On the site', 'at' => now()->getTimestamp(), 'text' => 'Punch has <b>corrected</b> its report.', 'note' => null],
                ['kind' => 'update', 'says' => 'Not needed', 'at' => now()->getTimestamp(), 'text' => null, 'note' => 'nothing new']]];
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['engine.test:8053/v1/story/1073' => Http::response($story), '*' => Http::response($state)]);
        $this->get(route('admin.news-engine.index'))->assertOk()->assertSee('name="follow"', false)->assertSee('Update and correct')->assertSee('changed 2 times');
        $this->get(route('admin.news-engine.story', 1073))->assertOk()->assertSee('Updates and corrections')->assertSee('Punch has <b>corrected</b> its report.')->assertSee('nothing new');
    }

    public function test_switches_and_numbers_are_sent_and_written_down(): void
    {
        $this->engine();
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->put(route('admin.news-engine.settings'), ['collect' => '1', 'write' => '0', 'photos' => '1', 'drawn' => '1', 'day' => 12,
            'desks' => ['nigeria' => ['on' => '1', 'aim' => 9, 'most' => 12], 'igbo' => ['on' => '0', 'aim' => 6, 'most' => 9]]])->assertRedirect()->assertSessionHas('message');
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r->data() === ['collect' => true, 'write' => false, 'photos' => true, 'drawn' => true, 'day' => 12,
            'desks' => ['nigeria' => ['on' => true, 'aim' => 9, 'most' => 12], 'igbo' => ['on' => false, 'aim' => 6, 'most' => 9]]]);
        $this->assertTrue(AuditLog::query()->where('event', 'news_engine.settings_updated')->where('user_id', $owner->id)->exists());
        $this->put(route('admin.news-engine.settings'), ['day' => 500])->assertSessionHasErrors('day');
    }

    public function test_wishes_are_sent_and_the_engines_refusal_is_shown(): void
    {
        $this->engine(['engine.test:8053/v1/wish' => Http::sequence()->push(['ok' => true])->push(['error' => 'this story is too old to write now'], 422)]);
        $this->signIn($this->staff(Role::Owner))->post(route('admin.news-engine.wish', 50), ['what' => 'yes'])->assertRedirect()->assertSessionHas('message');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/wish') && $r->data() === ['event' => 50, 'what' => 'yes']);
        $this->post(route('admin.news-engine.wish', 50), ['what' => 'yes'])->assertSessionHasErrors(['engine' => 'The engine says: this story is too old to write now.']);
        $this->post(route('admin.news-engine.wish', 50), ['what' => 'publish'])->assertSessionHasErrors('what');
        $this->assertSame(1, AuditLog::query()->where('event', 'news_engine.wish')->count());
    }

    public function test_a_source_is_switched_off_without_touching_the_others(): void
    {
        $this->engine();
        $this->signIn($this->staff(Role::Owner))->post(route('admin.news-engine.source'), ['id' => 'punch', 'on' => '0'])->assertRedirect();
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r->data() === ['off' => ['old-one', 'punch']]);
        $this->post(route('admin.news-engine.source'), ['id' => 'old-one', 'on' => '1'])->assertRedirect();
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r->data() === ['off' => []]);
    }

    public function test_one_story_with_its_proof_and_no_dangerous_links(): void
    {
        $this->engine(['engine.test:8053/v1/story/1073' => Http::response(['event' => 1073, 'title' => 'SSS frees two', 'desk' => 'movements', 'section' => 'politics', 'points' => 7.1,
            'why' => [['four outlets', 2.5]], 'state' => 'done', 'note' => null, 'chosen_at' => 1, 'at' => 2, 'cover' => ['kind' => 'design'],
            'package' => ['headline' => 'SSS releases two IPOB suspects', 'summary' => 'Sum', 'body' => "First para.\n\nSecond para.", 'section' => 'politics',
                'sources' => [['id' => 's1', 'url' => 'javascript:alert(1)', 'outlet' => 'Bad', 'title' => 't', 'excerpt' => 'words here']],
                'claims' => [['id' => 'k1', 'text' => 'They were freed.', 'source_ids' => ['s1']]]],
            'problems' => [], 'removed' => ['a sentence was taken out'], 'writer' => 'w', 'checker' => 'c', 'repairs' => 1,
            'reports' => [['outlet' => 'Punch', 'title' => 'Two freed', 'url' => 'https://punchng.com/a', 'published' => 1]]])]);
        $this->signIn($this->staff(Role::Owner))->get(route('admin.news-engine.story', 1073))->assertOk()
            ->assertSee('Second para.')->assertSee('a sentence was taken out')->assertSee('https://punchng.com/a')->assertDontSee('href="javascript:', false);
        $this->get(route('admin.news-engine.cover', ['headline' => 'SSS releases two IPOB suspects', 'desk' => 'movements']))->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get(route('admin.news-engine.cover', ['headline' => 'x', 'desk' => 'mars']))->assertSessionHasErrors('desk');
    }

    public function test_a_story_that_is_gone_answers_404(): void
    {
        $this->engine(['engine.test:8053/v1/story/9' => Http::response(['error' => 'this story is not known'], 404)]);
        $this->signIn($this->staff(Role::Owner))->get(route('admin.news-engine.story', 9))->assertNotFound();
    }

    public function test_an_engine_that_is_away_gives_a_plain_page_not_a_fault(): void
    {
        $this->signIn($this->staff(Role::Owner));
        Http::fake(fn () => throw new ConnectionException('refused at 10.0.0.9'));
        $this->get(route('admin.news-engine.index'))->assertOk()->assertSee('does not answer')->assertDontSee('10.0.0.9');
        $this->put(route('admin.news-engine.settings'), ['day' => 5, 'collect' => '1', 'write' => '1', 'photos' => '1', 'drawn' => '1'])->assertSessionHasErrors('engine');
        config(['news_engine.url' => '']);
        $this->get(route('admin.news-engine.index'))->assertOk()->assertSee('not connected');
    }

    public function test_strange_answers_are_not_believed(): void
    {
        $this->signIn($this->staff(Role::Owner));
        foreach ([Http::response('<html>hello</html>'), Http::response(['error' => 'the key is missing or wrong'], 401), Http::response(['now' => 1]), Http::response('', 302, ['Location' => 'http://evil.test'])] as $answer) {
            Http::swap(new \Illuminate\Http\Client\Factory);
            Http::fake(['*' => $answer]);
            $this->get(route('admin.news-engine.index'))->assertOk()->assertSee('does not answer');
        }
    }
}
