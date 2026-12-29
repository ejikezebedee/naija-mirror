<?php

namespace Tests\Feature\Newsroom;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Services\NewsEngine\NewsEngine;
use App\Services\Newsroom\AskFirst;
use App\Services\Newsroom\TransferProof;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

/**
 * The football engine beside the live newsroom's engine. Every test of the News engine page runs here again for the
 * football page, with the other engine connected too; none of them may knock at the other door. SIMULATION, as there.
 */
class FootballEngineScreenTest extends NewsEngineScreenTest
{
    protected const ENGINE = ['football-engine', 'football', 'Football engine'];

    private const OTHER = 'key-of-the-other-engine-0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();
        config(['news_engine.url' => 'http://other.test:8052', 'news_engine.key' => self::OTHER, 'news_engine.football' => ['url' => 'http://engine.test:8053', 'key' => self::KEY, 'token_prefix' => '']]);
    }

    protected function assertPostConditions(): void
    {
        if (! str_starts_with($this->name(), 'test_both_') && $this->name() !== 'test_football_is_switched_on_its_own_page_only') {
            Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'other.test') || $r->hasHeader('Authorization', 'Bearer '.self::OTHER));
        }
        parent::assertPostConditions();
    }

    public function test_an_engine_that_is_away_gives_a_plain_page_not_a_fault(): void
    {
        $this->signIn($this->staff(Role::Owner));
        Http::fake(fn () => throw new ConnectionException('refused at 10.0.0.9'));
        $this->get($this->to('index'))->assertOk()->assertSee('The football engine does not answer.')->assertDontSee('10.0.0.9');
        $this->put($this->to('settings'), ['day' => 5, 'collect' => '1'])->assertSessionHasErrors('engine');
        config(['news_engine.football.key' => '']);
        $this->get($this->to('index'))->assertOk()->assertSee('The football engine is not connected to this website yet.');
    }

    public function test_without_its_settings_there_is_no_football_engine(): void
    {
        config(['news_engine.football' => ['url' => '', 'key' => '', 'token_prefix' => '']]);
        $this->engine(['other.test:8052/*' => Http::response($this->state())]);
        $owner = $this->signIn($this->staff(Role::Owner));
        foreach ([['get', 'index'], ['get', 'sources'], ['get', 'ask-all.confirm'], ['get', 'story', 12], ['get', 'cover'], ['put', 'settings'], ['put', 'ask-all'], ['post', 'source'], ['post', 'wish', 12]] as $call) {
            $owner->{$call[0]}($this->to($call[1], $call[2] ?? []))->assertNotFound();
        }
        $this->assertSame(0, AuditLog::query()->where('event', 'like', 'news_engine.%')->count());
        $this->get(route('admin.dashboard'))->assertOk()->assertSee(route('admin.news-engine.index'))->assertDontSee('Football engine');
        Http::swap(new \Illuminate\Http\Client\Factory);
        config(['news_engine.url' => 'http://engine.test:8053', 'news_engine.key' => self::KEY]);
        $this->engine();
        $this->get(route('admin.news-engine.index'))->assertOk()->assertSee('News engine')->assertDontSee('Football engine')->assertDontSee('football-engine');
    }

    public function test_both_pages_do_the_same_under_the_same_guard(): void
    {
        $routes = fn (string $name) => collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_starts_with((string) $r->getName(), 'admin.'.$name.'.'))
            ->mapWithKeys(fn ($r) => [str_replace('admin.'.$name.'.', '', (string) $r->getName()) => [str_replace($name, '', $r->uri()), $r->methods(), $r->getActionName(), $r->wheres, $r->gatherMiddleware()]])->sortKeys()->all();
        $this->assertSame($routes('news-engine'), $routes('football-engine'));
        $this->assertSame(['ask-all', 'ask-all.confirm', 'cover', 'index', 'settings', 'source', 'sources', 'story', 'wish'], collect($routes('football-engine'))->keys()->sort()->values()->all());
        $this->assertContains('web', $routes('football-engine')['wish'][4]);
    }

    public function test_both_engines_have_their_own_door_and_their_own_page(): void
    {
        $news = $this->waiting(['event' => 12]);
        $news['package']['headline'] = $news['ask_package']['headline'] = 'Court frees two after a long trial';
        Http::fake(['other.test:8052/v1/state' => Http::response($this->state()), 'other.test:8052/v1/story/12' => Http::response($news),
            'engine.test:8053/v1/state' => Http::response(['reports_day' => 777] + $this->state()), 'engine.test:8053/v1/story/12' => Http::response($this->waiting(['event' => 12]))]);
        $menu = fn (string $here) => ['<a href="'.route('admin.news-engine.index').'" '.($here === 'news' ? ' aria-current="page" ' : '').'>News engine</a>', '<a href="'.route('admin.football-engine.index').'" '.($here === 'football' ? ' aria-current="page" ' : '').'>Football engine</a>'];
        $this->signIn($this->staff(Role::Owner))->get(route('admin.news-engine.index'))->assertOk()
            ->assertSee('<title>News engine', false)->assertSee('<h1>News engine</h1>', false)->assertSee('Football has a page of its own')->assertSeeInOrder($menu('news'), false)->assertSee('8,594')
            ->assertDontSee(self::KEY)->assertDontSee(self::OTHER);
        $this->get(route('admin.football-engine.index'))->assertOk()
            ->assertSee('<title>Football engine', false)->assertSee('<h1>Football engine</h1>', false)->assertSee('All other news has a page of its own')->assertSeeInOrder($menu('football'), false)->assertSee('777')->assertDontSee('8,594')
            ->assertDontSee(self::KEY)->assertDontSee(self::OTHER);
        $this->get(route('admin.news-engine.story', 12))->assertOk()->assertSee('Newsroom / News engine')->assertSee('Court frees two after a long trial')->assertDontSee('are said to want Dayo Testman');
        $this->get(route('admin.football-engine.story', 12))->assertOk()->assertSee('Newsroom / Football engine')->assertSee('Back to the Football engine')->assertSee('Dayo Testman')->assertDontSee('Court frees')
            ->assertSee('action="'.route('admin.football-engine.wish', 12).'"', false)->assertDontSee('action="'.route('admin.news-engine.wish', 12).'"', false);
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'http://other.test:8052/v1/story/12') && $r->hasHeader('Authorization', 'Bearer '.self::OTHER));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'other.test') === $r->hasHeader('Authorization', 'Bearer '.self::KEY));
    }

    public function test_football_is_switched_on_its_own_page_only(): void
    {
        $says = function (?bool $football): void {
            Http::swap(new \Illuminate\Http\Client\Factory);
            $state = $this->state(['settings' => ($football === null ? [] : ['football' => $football]) + $this->state()['settings']]);
            Http::fake(['*/v1/state' => Http::response($state), '*' => Http::response(['ok' => true])]);
        };
        $label = 'Football for Transfer Mirror';
        $still = 'The News engine still writes football stories too, although football has an engine of its own.';
        $news = route('admin.news-engine.index');
        $this->signIn($this->staff(Role::Owner));
        config(['news_engine.url' => 'http://engine.test:8053', 'news_engine.key' => self::KEY]);

        $says(false);
        $this->get($news)->assertOk()->assertDontSee($label)->assertDontSee('name="football"', false)->assertDontSee($still);
        $this->get(route('admin.football-engine.index'))->assertOk()->assertSee($label)->assertDontSee($still);
        $says(null);
        $this->get($news)->assertOk()->assertDontSee($label)->assertDontSee($still);
        // It says that it is on: one sentence and a button that sends this one switch and nothing else.
        $says(true);
        $page = $this->get($news)->assertOk()->assertDontSee($label)->assertSee($still);
        $this->assertSame(1, preg_match('~<form method="post" action="'.preg_quote(route('admin.news-engine.settings'), '~').'">((?:(?!</form>).)*Switch football off here(?:(?!</form>).)*)</form>~s', (string) $page->getContent(), $form));
        preg_match_all('~name="([^"]+)" value="([^"]*)"~', $form[1], $fields);
        $this->assertEquals(['football' => '0', '_method' => 'PUT'], array_diff_key(array_combine($fields[1], $fields[2]), ['_token' => 1]));
        $this->put(route('admin.news-engine.settings'), ['football' => '0'])->assertSessionHasNoErrors()->assertSessionHas('message');
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r->data() === ['football' => false]);
        // Nobody switches it on there again, whatever the form says; the rest is saved.
        $says(false);
        $this->put(route('admin.news-engine.settings'), ['football' => '1', 'day' => 7])->assertSessionHasNoErrors();
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r->data() === ['day' => 7]);
        $this->put(route('admin.football-engine.settings'), ['football' => '1', 'day' => 8])->assertSessionHasNoErrors();
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r->data() === ['football' => true, 'day' => 8]);
        $this->put(route('admin.news-engine.settings'), ['collect' => '1'])->assertSessionHasErrors('day');
        // Without a football engine the switch stands where it was.
        config(['news_engine.football' => ['url' => '', 'key' => '', 'token_prefix' => 'football-']]);
        $says(true);
        $this->get($news)->assertOk()->assertSee($label)->assertDontSee($still);
        $this->put(route('admin.news-engine.settings'), ['football' => '1', 'day' => 9])->assertSessionHasNoErrors();
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r->data() === ['football' => true, 'day' => 9]);
        $this->put(route('admin.news-engine.settings'), ['football' => '0'])->assertSessionHasErrors('day');
    }

    public function test_both_pages_work_when_the_other_engine_is_away(): void
    {
        foreach (['other.test' => ['news-engine', 'football-engine'], 'engine.test' => ['football-engine', 'news-engine']] as $away => [$silent, $works]) {
            Http::swap(new \Illuminate\Http\Client\Factory);
            Http::fake(fn (Request $r) => str_contains($r->url(), $away) ? throw new ConnectionException('down') : Http::response(str_contains($r->url(), 'sources') ? ['sources' => []] : $this->state()));
            $this->signIn($this->staff(Role::Owner))->get(route('admin.'.$silent.'.index'))->assertOk()->assertSee('No connection')->assertSee(route('admin.'.$works.'.index'));
            foreach (['index', 'sources'] as $page) {
                $this->get(route('admin.'.$works.'.'.$page))->assertOk()->assertDontSee('No connection');
            }
            $this->post(route('admin.'.$works.'.wish', 12), ['what' => 'no'])->assertSessionHasNoErrors();
        }
    }

    public function test_both_logs_name_the_engine_of_the_page_and_never_what_the_form_says(): void
    {
        Http::fake(['*/v1/story/12' => Http::response($this->waiting(['event' => 12])), '*' => Http::response(['ok' => true])]);
        $this->signIn($this->staff(Role::Owner));
        $this->post(route('admin.news-engine.wish', ['event' => 12, 'engine' => 'football']), ['engine' => 'football'] + $this->yes())->assertSessionHasNoErrors();
        $this->post(route('admin.football-engine.wish', ['event' => 12, 'engine' => 'news']), ['engine' => 'news'] + $this->yes())->assertSessionHasNoErrors();
        $this->assertSame([['news', 'News engine'], ['football', 'Football engine']], AuditLog::query()->where('event', 'news_engine.wish')->orderBy('id')->get()->map(fn ($l) => [$l->context['engine'] ?? null, $l->subject])->all());
        $this->assertSame(TransferProof::seen($this->waiting()['ask_package']), AuditLog::query()->where('event', 'news_engine.wish')->orderByDesc('id')->first()->context['seen']);
    }

    public function test_the_settings_on_the_server_are_read_under_these_names(): void
    {
        $file = file_get_contents(base_path('.env.example')).file_get_contents(base_path('.env.production.example'));
        foreach (['NEWS_ENGINE_FOOTBALL_URL' => 'url', 'NEWS_ENGINE_FOOTBALL_KEY' => 'key', 'NEWS_ENGINE_FOOTBALL_TOKEN_PREFIX' => 'token_prefix'] as $name => $setting) {
            $this->assertSame(2, preg_match_all('/^'.$name.'=$/m', $file), $name);
            $_SERVER[$name] = 'value-of-'.$setting;
            try {
                $this->assertSame('value-of-'.$setting, (require base_path('config/news_engine.php'))['football'][$setting] ?? null);
            } finally {
                unset($_SERVER[$name]);
            }
        }
        $this->assertSame(['url' => '', 'key' => '', 'token_prefix' => ''], (require base_path('config/news_engine.php'))['football']);
    }

    public function test_a_key_belongs_to_one_engine_or_to_none(): void
    {
        $of = fn (?string $name) => NewsEngine::ofToken($name)?->id;
        config(['news_engine.token' => 'news-pc', 'news_engine.football.token_prefix' => 'football-pc']);
        $this->assertSame(['news', 'football', null, null, null, null], array_map($of, ['news-pc', 'football-pc', 'another-pc', 'Football-PC', '', null]));
        config(['news_engine.football.token_prefix' => '']);
        $this->assertSame(['news', null, null, null], array_map($of, ['news-pc', 'football-pc', '', null]));
        // The same name for both: nobody can tell which engine speaks, so neither has a right.
        config(['news_engine.football.token_prefix' => 'news-pc']);
        $this->assertNull($of('news-pc'));
    }

    /** The engine as a small double that keeps what it is told. `null`: it does not know the switch. */
    private function keeps(?bool $asks): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['engine.test:8053/v1/state' => function () use (&$asks) {
            $state = $asks === null ? $this->state() : $this->asksAll($asks);

            return Http::response($state);
        }, 'engine.test:8053/v1/settings' => function (Request $r) use (&$asks) {
            $asks = $r->data()['ask_all'] ?? $asks;

            return Http::response(['settings' => ['ask_all' => $asks]]);
        }]);
    }

    private const PREFIX = ['news_engine.football.token_prefix' => 'football-'];

    public function test_the_site_keeps_the_question_itself_and_changes_it_with_the_engine(): void
    {
        config(self::PREFIX);
        $this->keeps(true);
        $this->signIn($owner = $this->staff(Role::Owner));
        $page = route('admin.football-engine.index');
        $apart = 'The engine and this website do not agree about this switch, and the stricter one counts: you are asked.';
        $this->get($page)->assertOk()->assertSeeInOrder(['Ask me before every football story', 'On: the football engine asks you before every story for Transfer Mirror, and this website takes none without your yes.',
            'Football that the live newsroom publishes under Sport is not included.', 'It is on.', 'Switch off'])->assertDontSee($apart)->assertDontSee('goes out until you say yes');
        $this->put(route('admin.football-engine.ask-all'), ['on' => '0', 'sure' => '1'])->assertSessionHasNoErrors()->assertSessionHas('message');
        $this->assertFalse(AskFirst::on());
        $this->get($page)->assertSee('It is off.')->assertDontSee($apart);
        $this->put(route('admin.football-engine.ask-all'), ['on' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue(AskFirst::on());
        $this->assertSame([['no', $owner->id], ['yes', $owner->id]], AuditLog::query()->where('event', 'news_engine.site_asks')->orderBy('id')->get()->map(fn ($l) => [$l->context['on'], (int) $l->user_id])->all());

        // They do not agree: the stricter one counts, and both ways out stand on the page.
        AskFirst::keep(false);
        $this->get($page)->assertSee('It is on.')->assertSee($apart)->assertSee('Switch off')->assertSee('Switch on for both');
        $this->get(route('admin.football-engine.ask-all.confirm'))->assertOk();
        AskFirst::keep(true);
        $this->keeps(false);
        $this->get($page)->assertSee('It is on.')->assertSee($apart);
        $this->get(route('admin.football-engine.ask-all.confirm'))->assertOk()->assertSee('Yes, stop asking me');
        // An engine that does not know the switch is no disagreement; the site asks.
        $this->keeps(null);
        $this->get($page)->assertSee('It is on.')->assertDontSee($apart);
    }

    public function test_off_counts_on_the_site_only_when_the_engine_has_confirmed_it_and_on_at_once(): void
    {
        config(self::PREFIX);
        $this->signIn($this->staff(Role::Owner));
        $off = fn () => $this->put(route('admin.football-engine.ask-all'), ['on' => '0', 'sure' => '1'])->assertSessionHasErrors('engine')->assertSessionMissing('message');
        $answers = [fn () => throw new ConnectionException('timed out'), fn () => Http::response(['ok' => true]), fn () => Http::response(['settings' => ['ask_all' => true]]), fn () => Http::response(['settings' => ['ask_all' => 0]]),
            fn () => Http::response(['error' => 'no'], 422), fn () => Http::response('', 500)];
        foreach ($answers as $n => $answer) {
            Http::swap(new \Illuminate\Http\Client\Factory);
            Http::fake(['*' => $answer]);
            $says = (string) $off()->baseResponse->getSession()->get('errors')->first('engine');
            $this->assertSame($n !== 4, str_ends_with($says, 'We do not know whether this was saved. Look at the switch again when the engine answers.'), $says);
            $this->assertTrue(AskFirst::on(), (string) $n);
        }
        // On: also when the engine is away, and the page still offers it.
        AskFirst::keep(false);
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(fn () => throw new ConnectionException('down'));
        $this->get(route('admin.football-engine.index'))->assertOk()->assertSee('No connection')->assertSee('It is off.')->assertSee('Switch on');
        $this->put(route('admin.football-engine.ask-all'), ['on' => '1'])->assertSessionHasErrors('engine')->assertSessionHas('message', 'This website holds back every new story for Transfer Mirror from now on, until you say yes.');
        $this->assertTrue(AskFirst::on());
        $this->get(route('admin.football-engine.index'))->assertSee('It is on.');
    }

    public function test_both_engines_known_only_football_has_the_question(): void
    {
        config(self::PREFIX);
        Http::fake(['other.test:8052/v1/state' => Http::response($this->asksAll(true))]);
        AskFirst::keep(false);
        $this->signIn($this->staff(Role::Owner))->get(route('admin.news-engine.index'))->assertOk()->assertDontSee('Ask me before')->assertDontSee('row for an older site');
        $this->get(route('admin.news-engine.ask-all.confirm'))->assertRedirect(route('admin.news-engine.index'));
        foreach (['0', '1'] as $on) {
            $this->put(route('admin.news-engine.ask-all'), ['on' => $on, 'sure' => '1'])->assertRedirect(route('admin.news-engine.index'))->assertSessionHasErrors('engine');
        }
        $this->assertFalse(AskFirst::on());
        Http::assertNotSent(fn (Request $r) => $r->method() !== 'GET');
    }

    public function test_both_pages_say_when_football_is_only_half_set_up(): void
    {
        $this->signIn($this->staff(Role::Owner));
        Http::fake(['*/v1/state' => Http::response($this->state())]);
        $names = ['url' => 'NEWS_ENGINE_FOOTBALL_URL', 'key' => 'NEWS_ENGINE_FOOTBALL_KEY', 'token_prefix' => 'NEWS_ENGINE_FOOTBALL_TOKEN_PREFIX'];
        $whole = ['url' => 'http://engine.test:8053', 'key' => self::KEY, 'token_prefix' => 'football-'];
        foreach ([['token_prefix'], ['key'], ['url'], ['url', 'key'], ['key', 'token_prefix'], []] as $missing) {
            config(['news_engine.football' => array_fill_keys($missing, '') + $whole]);
            $known = count(array_intersect($missing, ['url', 'key'])) < 2;
            foreach (['news-engine', ...($known ? ['football-engine'] : [])] as $name) {
                $page = $this->get(route('admin.'.$name.'.index'))->assertOk()->assertDontSee(self::KEY)->assertDontSee(self::OTHER);
                if ($missing === []) {
                    $page->assertDontSee('only half set up');
                } else {
                    $page->assertSee('The football engine is only half set up on the server. Missing: '.implode(', ', array_values(array_intersect_key($names, array_flip($missing)))).'.');
                }
                $this->assertSame(in_array('token_prefix', $missing, true), str_contains((string) $page->getContent(), 'cannot hold back a football story'));
            }
        }
        config(['news_engine.football' => ['url' => '', 'key' => '', 'token_prefix' => '']]);
        $this->get(route('admin.news-engine.index'))->assertDontSee('half set up');
    }
}
