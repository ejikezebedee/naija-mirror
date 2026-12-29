<?php

namespace Tests\Feature\Newsroom;

use App\Enums\Role;
use App\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use App\Services\Newsroom\TransferProof;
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

    protected const KEY = 'test-key-that-nobody-may-see-0123456789abcdef';

    /** Which of the two engines these tests are about: the name in its addresses, its name in the audit log, and its title. */
    protected const ENGINE = ['news-engine', 'news', 'News engine'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['news_engine.url' => 'http://engine.test:8053', 'news_engine.key' => self::KEY]);
    }

    /** @param  array<string, mixed>|int  $with */
    protected function to(string $page, array|int $with = []): string
    {
        return route('admin.'.static::ENGINE[0].'.'.$page, $with);
    }

    protected function state(array $change = []): array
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

    protected function engine(array $more = []): void
    {
        Http::fake($more + ['engine.test:8053/v1/state' => fn () => Http::response($this->state()), 'engine.test:8053/*' => fn () => Http::response(['ok' => true])]);
    }

    public function test_only_the_owner_and_administrators_come_in(): void
    {
        $this->engine();
        $this->get($this->to('index'))->assertRedirect();
        foreach ([Role::Editor, Role::Author, Role::FactChecker] as $role) {
            $this->signIn($this->staff($role));
            $this->get($this->to('index'))->assertForbidden();
            $this->get($this->to('sources'))->assertForbidden();
            $this->get($this->to('story', 1073))->assertForbidden();
            $this->put($this->to('settings'), ['day' => 5])->assertForbidden();
            $this->post($this->to('wish', 1073), ['what' => 'no'])->assertForbidden();
            $this->post($this->to('source'), ['id' => 'a', 'on' => '0'])->assertForbidden();
        }
        Http::assertNothingSent();
    }

    public function test_the_page_shows_what_the_engine_does_and_never_its_key(): void
    {
        $this->engine();
        $this->signIn($this->staff(Role::Owner))->get($this->to('index'))->assertOk()
            ->assertSee('<h1>'.static::ENGINE[2].'</h1>', false)->assertSee('<dt>AI today</dt><dd>asked 133 times, 99 good answers</dd>', false)->assertDontSee('Free AI')
            ->assertSee('458 of 489')->assertSee('SSS releases two IPOB suspects')->assertSee('still wrong after the last repair')->assertSee('Court jails governor')
            ->assertSee('Budget &lt;b&gt;day&lt;/b&gt;', false)->assertDontSee('<b>day</b>', false)->assertDontSee(self::KEY);
        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer '.self::KEY));
    }

    public function test_publishing_is_shown_as_it_is_and_can_be_switched(): void
    {
        $this->engine();
        $this->signIn($this->staff(Role::Owner))->get($this->to('index'))->assertOk()->assertSee('Publishing is off')
            ->assertSee('On the site')->assertSee('https://thenaijamirror.com/news/sss')->assertSee('G3 too few outlets')->assertSee('Publish finished stories');
        $this->put($this->to('settings'), ['publish' => '1', 'day' => 12])->assertRedirect()->assertSessionHasNoErrors();
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r->data() === ['publish' => true, 'day' => 12]);
        $state = $this->state();
        $state['settings']['publish'] = true;
        $state['site'] = ['ok' => true, 'note' => 'the automated newsroom is paused on the site'];
        $state['chosen'][0]['url'] = 'javascript:alert(1)';
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['*' => Http::response($state)]);
        $this->get($this->to('index'))->assertOk()->assertSee('Publishing is on')->assertSee('paused on the site')->assertDontSee('href="javascript:', false);
    }

    public function test_updates_and_corrections_have_a_switch_and_are_shown(): void
    {
        $this->engine();
        $owner = $this->signIn($this->staff(Role::Owner));
        // An engine that does not know this switch yet would refuse it, so it is not offered.
        $owner->get($this->to('index'))->assertOk()->assertDontSee('name="follow"', false);
        $this->put($this->to('settings'), ['follow' => '0', 'day' => 12])->assertSessionHasNoErrors();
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
        $this->get($this->to('index'))->assertOk()->assertSee('name="follow"', false)->assertSee('Update and correct')->assertSee('changed 2 times');
        $this->get($this->to('story', 1073))->assertOk()->assertSee('Updates and corrections')->assertSee('Punch has <b>corrected</b> its report.')->assertSee('nothing new');
    }

    public function test_switches_and_numbers_are_sent_and_written_down(): void
    {
        $this->engine();
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->put($this->to('settings'), ['collect' => '1', 'write' => '0', 'photos' => '1', 'drawn' => '1', 'day' => 12,
            'desks' => ['nigeria' => ['on' => '1', 'aim' => 9, 'most' => 12], 'igbo' => ['on' => '0', 'aim' => 6, 'most' => 9]]])->assertRedirect()->assertSessionHas('message');
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r->data() === ['collect' => true, 'write' => false, 'photos' => true, 'drawn' => true, 'day' => 12,
            'desks' => ['nigeria' => ['on' => true, 'aim' => 9, 'most' => 12], 'igbo' => ['on' => false, 'aim' => 6, 'most' => 9]]]);
        $this->assertSame([static::ENGINE[1], static::ENGINE[2]], [($log = AuditLog::query()->where('event', 'news_engine.settings_updated')->where('user_id', $owner->id)->sole())->context['engine'] ?? null, $log->subject]);
        $this->put($this->to('settings'), ['day' => 500])->assertSessionHasErrors('day');
    }

    public function test_wishes_are_sent_and_the_engines_refusal_is_shown(): void
    {
        $this->engine(['engine.test:8053/v1/wish' => Http::sequence()->push(['ok' => true])->push(['error' => 'this story is too old to write now'], 422)]);
        $this->signIn($this->staff(Role::Owner))->post($this->to('wish', 50), ['what' => 'yes'])->assertRedirect()->assertSessionHas('message');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/wish') && $r->data() === ['event' => 50, 'what' => 'yes']);
        $this->post($this->to('wish', 50), ['what' => 'yes'])->assertSessionHasErrors(['engine' => 'The engine says: this story is too old to write now.']);
        $this->post($this->to('wish', 50), ['what' => 'publish'])->assertSessionHasErrors('what');
        $this->assertSame(1, AuditLog::query()->where('event', 'news_engine.wish')->count());
    }

    /** @return array<string, mixed> a finished football story that waits for the owner */
    protected function asking(array $change = []): array
    {
        return array_replace(['event' => 77, 'title' => 'Club wants Testman', 'desk' => 'football', 'section' => 'transfer-mirror', 'points' => 6, 'breaking' => false, 'outlets' => 3, 'chosen_at' => now()->getTimestamp() - 7200,
            'state' => 'done', 'says' => 'Waits for your yes', 'note' => null, 'at' => now()->getTimestamp() - 600, 'headline' => 'Northgate Athletic are said to want Dayo Testman', 'summary' => 'x', 'cover' => 'design', 'wish' => null,
            'site' => null, 'site_note' => null, 'url' => null, 'ask' => 'It is a transfer rumour, <b>not</b> a confirmed deal'], $change);
    }

    public function test_stories_that_need_a_yes_stand_on_top_with_the_reason_and_the_way_to_the_story(): void
    {
        $state = $this->state();
        $state['chosen'][] = $this->asking();
        $state['chosen'][] = $this->asking(['event' => 78, 'headline' => 'Already on the site', 'site' => 'live', 'url' => 'https://thenaijamirror.com/news/x']);
        $state['chosen'][] = $this->asking(['event' => 79, 'headline' => 'Already answered', 'wish' => 'send']);
        $state['chosen'][] = $this->asking(['event' => 80, 'headline' => null, 'title' => 'Still being written', 'state' => 'writing']);
        $this->engine(['engine.test:8053/v1/state' => Http::response($state)]);
        $page = $this->signIn($this->staff(Role::Owner))->get($this->to('index'))->assertOk()
            ->assertSeeInOrder(['Waiting for your yes', 'Northgate Athletic are said to want Dayo Testman', 'It is a transfer rumour, &lt;b&gt;not&lt;/b&gt; a confirmed deal', 'Read and decide', 'Do not publish', 'Chosen stories, last 3 days'], false)
            ->assertDontSee('<b>not</b>', false)->assertSee($this->to('story', 77));
        $panel = \Illuminate\Support\Str::betweenFirst((string) $page->getContent(), 'id="ask"', '</section>');
        $this->assertStringNotContainsString('value="send"', (string) $page->getContent(), 'nobody publishes from the list');
        $this->assertSame(1, substr_count($panel, 'Read and decide'));
        $this->assertSame(1, substr_count($panel, 'value="no"'));
        $this->assertStringNotContainsString('Already on the site', $panel);
        $this->assertStringNotContainsString('Still being written', $panel);
        $this->assertStringContainsString('Will be published', $panel);
        // The list below says where the decision is made and offers no second pair of buttons for the same story.
        $rest = \Illuminate\Support\Str::after((string) $page->getContent(), 'id="stories"');
        $this->assertStringNotContainsString('action="'.$this->to('wish', 77), $rest);
        $this->assertStringContainsString('Waits for your yes, above', $rest);
    }

    /** The page of a story that waits, as the engine sends it: the text that waits, and its mark. */
    protected function waiting(array $change = []): array
    {
        $package = ['headline' => 'Northgate Athletic are said to want Dayo Testman', 'summary' => 'Sum', 'body' => 'The whole text.', 'section' => 'transfer-mirror', 'format' => 'transfer-radar', 'transfer_status' => 'interest', 'deal' => ['player' => 'Dayo Testman', 'to' => 'Northgate Athletic'],
            'sources' => [['id' => 's1', 'url' => 'https://punchng.com/a', 'outlet' => 'Punch', 'title' => 't', 'excerpt' => 'words here']], 'claims' => []];

        return array_replace(['event' => 77, 'title' => 'Club wants Testman', 'desk' => 'football', 'section' => 'transfer-mirror', 'points' => 6, 'why' => [], 'state' => 'done', 'note' => null, 'chosen_at' => 1, 'at' => 2, 'cover' => ['kind' => 'design'],
            'package' => $package, 'problems' => [], 'removed' => [], 'writer' => 'w', 'checker' => 'c', 'repairs' => 0, 'reports' => [], 'ask' => 'It is a transfer rumour', 'ask_text' => 'abc123', 'ask_package' => $package], $change);
    }

    /** The form of the button "Publish" as the page of this story prints it. */
    protected function yes(?array $story = null): array
    {
        $story ??= $this->waiting();

        return ['what' => 'send', 'text' => $story['ask_text'], 'seen' => TransferProof::seen($story['ask_package'])];
    }

    public function test_the_yes_and_the_no_are_sent_and_the_log_says_who_pressed_and_for_which_text(): void
    {
        $this->engine(['engine.test:8053/v1/story/77' => Http::response($this->waiting())]);
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->post($this->to('wish', 77), $this->yes())->assertRedirect()->assertSessionHas('message', 'Your yes is sent. The engine publishes this story next, if the site takes it.');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/wish') && $r->data() === ['event' => 77, 'what' => 'send', 'text' => 'abc123']);
        $this->post($this->to('wish', 78), ['what' => 'no'])->assertSessionHas('message');
        $log = AuditLog::query()->where('event', 'news_engine.wish')->orderBy('id')->get();
        $this->assertSame([[$owner->id, 77, 'send', static::ENGINE[1], static::ENGINE[2]], [$owner->id, 78, 'no', static::ENGINE[1], static::ENGINE[2]]],
            $log->map(fn ($l) => [(int) $l->user_id, (int) $l->context['story'], $l->context['what'], $l->context['engine'] ?? null, $l->subject])->all());
        $this->assertSame(TransferProof::seen($this->waiting()['ask_package']), $log[0]->context['seen']);
        $this->signIn($this->staff(Role::Editor))->post($this->to('wish', 77), ['what' => 'send', 'text' => 'abc123'])->assertForbidden();
    }

    public function test_nobody_says_yes_to_a_text_he_has_not_seen(): void
    {
        $old = $this->waiting();
        unset($old['ask_package']);
        $this->engine(['engine.test:8053/v1/story/77' => Http::sequence()->push($this->waiting(['ask_text' => 'new456']))->push($old)->push($this->waiting(['ask' => null, 'ask_text' => null, 'ask_package' => null]))]);
        $this->signIn($this->staff(Role::Owner))->post($this->to('wish', 77), ['what' => 'send', 'text' => 'abc123'])->assertSessionHasErrors(['engine' => 'The text has changed since you saw it. Please read it again.']);
        $this->post($this->to('wish', 77), ['what' => 'send'])->assertSessionHasErrors(['engine' => 'The '.mb_strtolower(static::ENGINE[2]).' does not say which text is waiting, so nothing was published. It needs an update first.']);
        $this->post($this->to('wish', 77), ['what' => 'send', 'text' => 'abc123'])->assertSessionHasErrors('engine');
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/v1/wish'));
        $this->assertSame(0, AuditLog::query()->where('event', 'news_engine.wish')->count());
    }

    public function test_the_words_on_the_page_are_the_words_of_the_yes(): void
    {
        // The engine keeps its own mark, but the words behind it are others than the page showed.
        $other = $this->waiting();
        $other['ask_package']['headline'] = 'Northgate Athletic sign Dayo Testman';
        $this->engine(['engine.test:8053/v1/story/77' => Http::sequence()->push($this->waiting())->push($other)->push($other)->push($this->waiting())]);
        $page = $this->signIn($this->staff(Role::Owner))->get($this->to('story', 77))->assertOk()->assertSee('name="seen" value="'.$this->yes()['seen'].'"', false);
        $this->assertSame(1, substr_count((string) $page->getContent(), 'name="seen"'));
        foreach ([$this->yes(), ['seen' => null] + $this->yes()] as $form) {
            $this->post($this->to('wish', 77), $form)->assertSessionHasErrors(['engine' => 'The text has changed since you saw it. Please read it again.']);
        }
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/v1/wish'));
        $this->post($this->to('wish', 77), $this->yes())->assertSessionHasNoErrors();
    }

    public function test_the_page_says_what_the_yes_covers(): void
    {
        $sealed = $this->waiting();
        $sealed['ask_package'] = ['format' => 'deal-sealed', 'transfer_status' => null] + $sealed['ask_package'];
        $desk = \App\Models\User::query()->create(['name' => 'Desk', 'email' => 'desk@example.invalid', 'password' => 'a-long-test-password', 'role' => 'ai_desk']);
        $media = \App\Models\Media::query()->create(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'status' => 'approved', 'original_name' => 'g.png', 'mime' => 'image/png', 'size' => 1, 'width' => 1600, 'height' => 900, 'sha256' => str_repeat('b', 64),
            'alt' => 'Graphic of the move', 'credit' => 'Photo: A Tester', 'license' => \App\Services\Newsroom\DrawnCovers::GRAPHIC.', with a photo under CC BY 4.0', 'scan_status' => 'clean', 'uploaded_by' => $desk->id,
            'variants' => [['format' => 'jpeg', 'width' => 1200, 'height' => 675, 'path' => 'media/g/1200.jpg']]]);
        $graphic = $this->waiting(['cover' => ['kind' => 'graphic', 'media' => $media->id]]);
        $strange = $this->waiting(['cover' => ['kind' => 'graphic', 'media' => 999]]);
        $this->engine(['engine.test:8053/v1/story/77' => Http::sequence()->push($sealed)->push($graphic)->push($strange)->push($graphic)->push($this->waiting())]);
        $yes = 'Your yes is for the words, the facts and the address on this page. '.(static::ENGINE[1] === 'football'
            ? 'No photo and no graphic goes out with this yes, only the cover this website draws from this headline, or none. If one comes later, you are asked again and see it here.' : 'The picture is not part of it and may still change.');
        $this->signIn($this->staff(Role::Owner))->get($this->to('story', 77))->assertOk()->assertSee('Readers will be told that this transfer is officially confirmed')->assertSee($yes);
        $this->get($this->to('story', 77))->assertOk()->assertSee('media/g/1200.jpg', false)->assertSee('Graphic of the move')->assertSee('Photo: A Tester')->assertSee($yes)->assertDontSee('officially confirmed');
        $this->get($this->to('story', 77))->assertOk()->assertSee('A picture belongs to this story, but this page cannot show it.')->assertSee($yes);
        $media->forceFill(['license' => 'CC BY 4.0'])->save();
        $this->get($this->to('story', 77))->assertOk()->assertSee('cannot show it')->assertDontSee('media/g/1200.jpg', false);
        $this->get($this->to('story', 77))->assertOk()->assertDontSee('cannot show it');
    }

    public function test_the_address_stands_on_the_page_as_readers_get_it(): void
    {
        $with = fn (array $more) => $this->waiting(['ask_package' => $more + $this->waiting()['ask_package']]);
        $change = ['story' => 5, 'type' => 'update', 'note' => 'One more club is named now.', 'revision' => 3];
        $this->engine(['engine.test:8053/v1/story/77' => Http::sequence()->push($with(['slug' => 'Dayo Testman wanted']))->push($with([]))->push($with(['change' => $change]))]);
        $this->signIn($this->staff(Role::Owner))->get($this->to('story', 77))->assertOk()->assertSee(route('article', 'dayo-testman-wanted'));
        $this->get($this->to('story', 77))->assertOk()->assertSee('Made by this website from the headline');
        $this->get($this->to('story', 77))->assertOk()->assertSee('The address of the story stays as it is.')->assertSee('Your yes is for the words and the facts on this page.')->assertDontSee('from the headline')
            ->{static::ENGINE[1] === 'football' ? 'assertSee' : 'assertDontSee'}('A photo that is on the story now stays.');
        $p = $this->waiting()['ask_package'];
        $this->assertNotSame(TransferProof::seen($p), TransferProof::seen(['slug' => 'dayo-testman-wanted'] + $p));
        $this->assertSame(TransferProof::seen(['change' => $change] + $p), TransferProof::seen(['change' => $change, 'slug' => 'x'] + $p));
    }

    public function test_the_picture_of_the_yes_is_shown_from_the_library_and_kept_in_the_log(): void
    {
        $desk = app(\App\Services\Newsroom\NewsroomAccount::class)->ensure();
        $make = fn (array $more = []) => \App\Models\Media::query()->create($more + ['uuid' => (string) \Illuminate\Support\Str::uuid(), 'status' => 'approved', 'original_name' => 'g.png', 'mime' => 'image/png', 'size' => 1, 'width' => 1600, 'height' => 900, 'sha256' => str_repeat('b', 64),
            'alt' => 'Graphic of the move', 'caption' => 'Made by us.', 'credit' => 'The Naija Mirror', 'license' => \App\Services\Newsroom\DrawnCovers::GRAPHIC, 'scan_status' => 'clean', 'uploaded_by' => $desk->id,
            'variants' => [['format' => 'jpeg', 'width' => 1200, 'height' => 675, 'path' => 'media/g/1200.jpg']]]);
        $media = $make();
        $says = ['media_id' => $media->id, 'alt' => 'Graphic of the move', 'caption' => 'Made by us.', 'credit' => 'The Naija Mirror'];
        $answer = $this->waiting(['ask_cover' => $says]);
        $this->engine(['engine.test:8053/v1/story/77' => function () use (&$answer) {
            return Http::response($answer);
        }]);
        $mark = TransferProof::pictureSeen($media);
        $page = $this->signIn($this->staff(Role::Owner))->get($this->to('story', 77))->assertOk()
            ->assertSeeInOrder(['Your yes is for the words, the facts, the address and the picture on this page.', 'media/g/1200.jpg', 'Made by us.', 'The Naija Mirror', 'Read out to those who cannot see it: Graphic of the move'])
            ->assertSee('name="picture" value="'.$mark.'"', false)->assertDontSee('may still change')->assertSee('value="send"', false);
        $this->assertSame(1, substr_count((string) $page->getContent(), 'class="engine-cover"'));

        // Another picture, or none, since he read the page.
        $changed = ['engine' => 'The picture has changed since you saw it. Please look at it again.'];
        foreach ([null, '', str_repeat('0', 64)] as $old) {
            $this->post($this->to('wish', 77), ['picture' => $old] + $this->yes())->assertSessionHasErrors($changed);
        }
        $answer = $this->waiting(['ask_cover' => null]);
        $this->post($this->to('wish', 77), ['picture' => $mark] + $this->yes())->assertSessionHasErrors($changed);

        // It must be a picture that readers can get.
        $foreign = $make(['uploaded_by' => $this->staff(Role::Editor)->id]);
        $waits = $make(['status' => 'staging']);
        foreach ([['media_id' => 999], ['media_id' => (string) $media->id], ['media_id' => $foreign->id], ['media_id' => $waits->id], 'x', []] as $wrong) {
            $answer = $this->waiting(['ask_cover' => is_array($wrong) && $wrong !== [] ? $wrong + $says : $wrong]);
            $this->get($this->to('story', 77))->assertOk()->assertSee('The picture that belongs to this story cannot be shown here, so you cannot say yes yet.')->assertDontSee('value="send"', false)->assertSee('value="no"', false)->assertDontSee('media/g/1200.jpg', false);
            $this->post($this->to('wish', 77), ['picture' => $mark] + $this->yes())->assertSessionHasErrors('engine');
        }
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/v1/wish'));
        $this->assertSame(0, AuditLog::query()->where('event', 'news_engine.wish')->count());

        // The words in the library have changed since the engine asked: the page shows those of today, and his yes is for them.
        $media->forceFill(['caption' => 'Made by us today.'])->save();
        $answer = $this->waiting(['ask_cover' => ['alt' => 'Another'] + $says]);
        $this->post($this->to('wish', 77), ['picture' => $mark] + $this->yes())->assertSessionHasErrors($changed);
        $mark = TransferProof::pictureSeen($media);
        $this->get($this->to('story', 77))->assertOk()->assertSee('Made by us today.')->assertDontSee('Made by us.')->assertSee('Graphic of the move')->assertSee('name="picture" value="'.$mark.'"', false)->assertSee('value="send"', false);
        $this->post($this->to('wish', 77), ['picture' => $mark] + $this->yes())->assertSessionHasNoErrors();
        $log = AuditLog::query()->where('event', 'news_engine.wish')->sole();
        $this->assertSame([$mark, (string) $media->id], [$log->context['picture'] ?? null, $log->context['media'] ?? null]);
        // Without a picture on the page the log says nothing of one.
        $answer = $this->waiting(['ask_cover' => null]);
        $this->post($this->to('wish', 77), $this->yes())->assertSessionHasNoErrors();
        $this->assertArrayNotHasKey('picture', AuditLog::query()->where('event', 'news_engine.wish')->orderByDesc('id')->firstOrFail()->context);
    }

    public function test_a_waiting_change_of_a_live_story_shows_the_new_text(): void
    {
        $change = ['story' => 5, 'type' => 'correction', 'note' => 'An earlier version named another club.'];
        $story = $this->waiting(['site' => 'live']);
        $story['ask_package'] = ['body' => 'The new text that waits.', 'change' => $change + ['revision' => 3]] + $story['ask_package'];
        $state = $this->state();
        $state['chosen'][] = $this->asking(['site' => 'live', 'url' => 'https://thenaijamirror.com/news/x', 'ask_text' => 'abc123', 'ask_package' => $story['ask_package']]);
        $this->engine(['engine.test:8053/v1/state' => Http::response($state), 'engine.test:8053/v1/story/77' => Http::response($story)]);
        $this->signIn($this->staff(Role::Owner))->get($this->to('story', 77))->assertOk()
            ->assertSee('The new text that waits.')->assertDontSee('The whole text.')->assertSee('name="text" value="abc123"', false)
            ->assertSee('Correction of story 5 on the site')->assertSee('An earlier version named another club.');
        $this->get($this->to('index'))->assertOk()->assertSee('Waiting for your yes')->assertDontSee('name="text"', false)
            ->assertSee('Correction of story 5 on the site')->assertSee('An earlier version named another club.');
        $this->post($this->to('wish', 77), $this->yes($story))->assertSessionHasNoErrors();
        $this->assertSame(TransferProof::seen(['change' => $change] + $story['ask_package']), AuditLog::query()->where('event', 'news_engine.wish')->sole()->context['seen']);
    }

    public function test_a_no_counts_on_the_site_even_when_the_engine_does_not_answer(): void
    {
        $this->engine(['engine.test:8053/v1/wish' => fn () => throw new ConnectionException('down'), 'engine.test:8053/v1/story/77' => Http::response($this->waiting())]);
        $this->signIn($this->staff(Role::Owner));
        foreach (['no', 'again', 'send', 'yes'] as $what) {
            $this->post($this->to('wish', 77), ['what' => $what] + $this->yes())->assertSessionHasErrors('engine');
        }
        $this->assertSame(['no', 'again'], AuditLog::query()->where('event', 'news_engine.wish')->orderBy('id')->get()->map(fn ($l) => $l->context['what'])->all());
    }

    public function test_the_whole_story_is_read_before_the_yes(): void
    {
        $story = $this->waiting();
        $this->engine(['engine.test:8053/v1/story/77' => Http::sequence()->push($story)->push(['ask' => null] + $story)]);
        $page = $this->signIn($this->staff(Role::Owner))->get($this->to('story', 77))->assertOk()
            ->assertSee('This story waits for your yes')->assertSee('It is a transfer rumour')->assertSee('The whole text.')->assertSee('words here')->assertSee('value="send"', false)->assertSee('value="no"', false)
            ->assertSee('Transfer Radar')->assertSee('Interest')->assertSee('Dayo Testman');
        $this->assertStringContainsString(e($this->to('cover', ['headline' => $story['package']['headline'], 'desk' => 'football'])), (string) $page->getContent());
        $this->get($this->to('cover', ['headline' => $story['package']['headline'], 'desk' => 'football']))->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get($this->to('story', 77))->assertOk()->assertDontSee('waits for your yes')->assertDontSee('value="send"', false);
    }

    public function test_everything_the_yes_covers_stands_on_the_page(): void
    {
        $story = $this->waiting();
        $story['ask_package'] = ['kind' => 'analysis', 'also_in' => ['igbo-sports'], 'countries' => ['ghana'], 'body' => "The whole text.\n\nSources: [Punch](https://punchng.com/a) say that Dayo Testman has signed.\n\nThe end.\n\nSources: [Punch says it is done](https://punchng.com/a)",
            'claims' => [['id' => 'C1', 'text' => 'He is wanted.', 'attributed_to' => 'A Test Spokesman', 'consequential' => true, 'source_ids' => ['s1']]],
            'quotes' => [['text' => 'We want him here', 'source_id' => 's1', 'speaker' => 'A Test Coach']],
            'sources' => [['id' => 's1', 'url' => 'https://punchng.com/sports/a-long-address', 'outlet' => 'Punch', 'english' => false, 'type' => 'official', 'title' => 'The title of the report', 'excerpt' => 'words here', 'published_at' => '2026-12-21T09:30:00+01:00'],
                ['id' => 's2', 'url' => 'javascript:alert(1)', 'outlet' => 'Odd', 'title' => 'Odd', 'excerpt' => 'odd words']]] + $story['ask_package'];
        $this->engine(['engine.test:8053/v1/story/77' => Http::response($story)]);
        $this->signIn($this->staff(Role::Owner))->get($this->to('story', 77))->assertOk()
            ->assertSee('say that Dayo Testman has signed.')->assertSee('Punch says it is done')->assertSee('A Test Spokesman')
            ->assertSee('The title of the report')->assertSee('https://punchng.com/sports/a-long-address')->assertSee('2026-12-21T09:30:00+01:00')
            ->assertSee('We want him here')->assertSee('A Test Coach')->assertSee('Not in English')->assertSee('Main point')
            ->assertSee('transfer-mirror')->assertSee('Analysis')->assertSee('igbo-sports')->assertSee('Ghana')
            ->assertSee('javascript:alert(1)')->assertDontSee('href="javascript:', false);

        // And everything readers see is in the mark: another word anywhere is another text.
        $p = $story['ask_package'];
        $mark = TransferProof::seen($p);
        foreach (['kind' => 'news', 'also_in' => ['igbo-culture'], 'countries' => ['nigeria'], 'section' => 'sports'] as $field => $other) {
            $this->assertNotSame($mark, TransferProof::seen([$field => $other] + $p), $field);
        }
        foreach (['published_at' => '2026-12-20', 'type' => 'media', 'title' => 'x', 'url' => 'https://punchng.com/b'] as $field => $other) {
            $this->assertNotSame($mark, TransferProof::seen(['sources' => [[$field => $other] + $p['sources'][0], $p['sources'][1]]] + $p), $field);
        }
        foreach (['english' => true] as $field => $other) {
            $this->assertNotSame($mark, TransferProof::seen(['sources' => [[$field => $other] + $p['sources'][0], $p['sources'][1]]] + $p), $field);
        }
        $this->assertNotSame($mark, TransferProof::seen(['claims' => [['consequential' => false] + $p['claims'][0]]] + $p), 'consequential');
        foreach (['text' => 'We have him here', 'speaker' => 'Another Coach', 'source_id' => 's2'] as $field => $other) {
            $this->assertNotSame($mark, TransferProof::seen(['quotes' => [[$field => $other] + $p['quotes'][0]]] + $p), $field);
        }
        // The gate writes true for "1" and nothing for a source in English.
        $this->assertSame($mark, TransferProof::seen(['claims' => [['consequential' => 1] + $p['claims'][0]], 'sources' => [$p['sources'][0], ['english' => true] + $p['sources'][1]]] + $p));
        $this->assertSame(TransferProof::seen(['quotes' => []] + $p), TransferProof::seen(['quotes' => null] + $p));
        // What the gate spells in its own way is the same text: a place by its name or its slug, and one the site does not cover.
        $this->assertSame($mark, TransferProof::seen(['countries' => ['Ghana', 'atlantis']] + $p));
        $this->assertSame(TransferProof::seen(['also_in' => []] + $p), TransferProof::seen(['also_in' => null] + $p));
    }

    public function test_the_football_switch_is_offered_only_by_an_engine_that_knows_it(): void
    {
        $this->engine();
        $this->signIn($this->staff(Role::Owner))->get($this->to('index'))->assertOk()->assertDontSee('name="football"', false)->assertDontSee('Waiting for your yes');
        $this->put($this->to('settings'), ['football' => '1', 'day' => 12])->assertSessionHasNoErrors();
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r->data() === ['football' => true, 'day' => 12]);
        $state = $this->state();
        $state['settings']['football'] = true;
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['*' => Http::response($state)]);
        $this->get($this->to('index'))->assertOk()->assertSee('name="football" value="1" checked', false)->assertSee('Transfer Mirror');
    }

    public function test_a_source_is_switched_off_without_touching_the_others(): void
    {
        $this->engine();
        $this->signIn($this->staff(Role::Owner))->post($this->to('source'), ['id' => 'punch', 'on' => '0'])->assertRedirect();
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r->data() === ['off' => ['old-one', 'punch']]);
        $this->post($this->to('source'), ['id' => 'old-one', 'on' => '1'])->assertRedirect();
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
        $this->signIn($this->staff(Role::Owner))->get($this->to('story', 1073))->assertOk()
            ->assertSee('Second para.')->assertSee('a sentence was taken out')->assertSee('https://punchng.com/a')->assertDontSee('href="javascript:', false);
        $this->get($this->to('cover', ['headline' => 'SSS releases two IPOB suspects', 'desk' => 'movements']))->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get($this->to('cover', ['headline' => 'x', 'desk' => 'mars']))->assertSessionHasErrors('desk');
    }

    public function test_a_story_that_is_gone_answers_404(): void
    {
        $this->engine(['engine.test:8053/v1/story/9' => Http::response(['error' => 'this story is not known'], 404)]);
        $this->signIn($this->staff(Role::Owner))->get($this->to('story', 9))->assertNotFound();
    }

    public function test_an_engine_that_is_away_gives_a_plain_page_not_a_fault(): void
    {
        $this->signIn($this->staff(Role::Owner));
        Http::fake(fn () => throw new ConnectionException('refused at 10.0.0.9'));
        $this->get($this->to('index'))->assertOk()->assertSee('does not answer')->assertDontSee('10.0.0.9');
        $this->put($this->to('settings'), ['day' => 5, 'collect' => '1', 'write' => '1', 'photos' => '1', 'drawn' => '1'])->assertSessionHasErrors('engine');
        config(['news_engine.url' => '']);
        $this->get($this->to('index'))->assertOk()->assertSee('not connected');
    }

    public function test_strange_answers_are_not_believed(): void
    {
        $this->signIn($this->staff(Role::Owner));
        foreach ([Http::response('<html>hello</html>'), Http::response(['error' => 'the key is missing or wrong'], 401), Http::response(['now' => 1]), Http::response('', 302, ['Location' => 'http://evil.test'])] as $answer) {
            Http::swap(new \Illuminate\Http\Client\Factory);
            Http::fake(['*' => $answer]);
            $this->get($this->to('index'))->assertOk()->assertSee('does not answer');
        }
    }

    /** @return array<string, mixed> the state of an engine that knows the question before every football story */
    protected function asksAll(bool $on): array
    {
        $state = $this->state();
        $state['settings']['ask_all'] = $on;
        // The engine also sends the switch as if it were a desk, for a site that does not know it.
        $state['desks'][] = ['id' => 'ask-all', 'name' => 'Ask me (row for an older site)', 'on' => $on, 'aim' => 1, 'most' => 0, 'chosen' => 0, 'finished' => 0];

        return $state;
    }

    public function test_the_question_before_every_football_story_has_a_plain_switch(): void
    {
        $this->engine(['engine.test:8053/v1/state' => Http::sequence()->push($this->asksAll(true))->push($this->asksAll(false))]);
        $page = $this->signIn($this->staff(Role::Owner))->get($this->to('index'))->assertOk()
            ->assertSeeInOrder(['Ask me before every football story', ...(static::ENGINE[1] === 'football'
                ? ['On: the football engine asks you before every story for Transfer Mirror', 'Football that the live newsroom publishes under Sport is not included.']
                // One engine asks about football in every section.
                : ['On: the news engine asks you before every football story, in every section, also under Sport.']), 'It is on.', 'Switch off'])
            ->assertSee('<form method="get" action="'.$this->to('ask-all.confirm').'"', false)->assertDontSee('row for an older site');
        $this->assertStringNotContainsString('name="desks[ask-all]', (string) $page->getContent());
        $this->get($this->to('index'))->assertOk()->assertSeeInOrder(['Ask me before every football story', 'It is off.', 'Switch on'])
            ->assertDontSee('row for an older site')->assertDontSee('<form method="get" action="'.$this->to('ask-all.confirm').'"', false);
        $this->put($this->to('ask-all'), ['on' => '1'])->assertRedirect($this->to('index'))->assertSessionHasNoErrors()->assertSessionHas('message');
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && str_ends_with($r->url(), '/v1/settings') && $r->data() === ['ask_all' => true]);
        $log = AuditLog::query()->where('event', 'news_engine.settings_updated')->sole();
        $this->assertSame(['{"ask_all":true}', static::ENGINE[1]], [$log->context['settings'], $log->context['engine'] ?? null]);
    }

    public function test_an_engine_that_does_not_know_the_question_shows_nothing_of_it(): void
    {
        $strange = $this->state();
        $strange['settings']['ask_all'] = 'yes';
        $this->engine(['engine.test:8053/v1/state' => Http::sequence()->push($this->state())->push($strange)->push($this->state())]);
        $this->signIn($this->staff(Role::Owner))->get($this->to('index'))->assertOk()->assertDontSee('Ask me before');
        $this->get($this->to('index'))->assertOk()->assertDontSee('Ask me before');
        $this->get($this->to('ask-all.confirm'))->assertRedirect($this->to('index'));
    }

    public function test_switching_the_question_off_asks_once_more_in_plain_words(): void
    {
        $this->engine(['engine.test:8053/v1/state' => Http::response($this->asksAll(true)), 'engine.test:8053/v1/settings' => Http::response(['settings' => ['ask_all' => false]])]);
        $this->signIn($owner = $this->staff(Role::Owner))->get($this->to('ask-all.confirm'))->assertOk()
            ->assertSeeInOrder(['Stop asking before every football story?', 'ordinary football news', 'the club or the league has confirmed',
                'A transfer that is not finished or not proved still waits for your yes when its status, the headline or the summary tells of it. A mention that stands only further down in the story may go out without it.',
                static::ENGINE[1] === 'football' ? 'Football that the live newsroom publishes under Sport has never waited for your yes' : 'This is about football in every section, also under Sport.', 'Yes, stop asking me', 'No, keep asking me'])
            ->assertDontSee('Rumours')
            ->assertSee(static::ENGINE[2])->assertSee('name="_token"', false)->assertSee('name="sure" value="1"', false)->assertDontSee('<script>', false);
        // Without the second answer nothing changes, and neither does it by the way of the other switches.
        $this->put($this->to('ask-all'), ['on' => '0'])->assertRedirect($this->to('ask-all.confirm'));
        $this->put($this->to('ask-all'), ['on' => '0', 'sure' => '0'])->assertRedirect($this->to('ask-all.confirm'));
        $this->put($this->to('ask-all'), [])->assertSessionHasErrors('on');
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PUT');
        $this->put($this->to('settings'), ['day' => 12, 'ask_all' => '0', 'desks' => ['ask-all' => ['on' => '0', 'aim' => 1, 'most' => 0], 'nigeria' => ['on' => '1', 'aim' => 9, 'most' => 12]]])->assertSessionHasNoErrors();
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r->data() === ['day' => 12, 'desks' => ['nigeria' => ['on' => true, 'aim' => 9, 'most' => 12]]]);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PUT' && str_contains($r->body(), 'ask'));
        $this->put($this->to('ask-all'), ['on' => '0', 'sure' => '1'])->assertRedirect($this->to('index'))->assertSessionHas('message');
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r->data() === ['ask_all' => false]);
        $log = AuditLog::query()->where('event', 'news_engine.settings_updated')->orderByDesc('id')->first();
        $this->assertSame(['{"ask_all":false}', $owner->id, static::ENGINE[2]], [$log->context['settings'], (int) $log->user_id, $log->subject]);
        if (static::ENGINE[1] === 'news') {
            $this->get($this->to('index'))->assertDontSee('every story for Transfer Mirror');
            $this->get($this->to('ask-all.confirm'))->assertDontSee('every story for Transfer Mirror')->assertDontSee('has never waited');
        }
        foreach ([Role::Editor, Role::Author] as $role) {
            $this->signIn($this->staff($role))->get($this->to('ask-all.confirm'))->assertForbidden();
            $this->put($this->to('ask-all'), ['on' => '0', 'sure' => '1'])->assertForbidden();
        }
    }

    public function test_the_question_stays_as_it_is_when_the_engine_is_away(): void
    {
        Http::fake(fn () => throw new ConnectionException('down'));
        $this->signIn($this->staff(Role::Owner))->get($this->to('ask-all.confirm'))->assertRedirect($this->to('index'));
        $this->put($this->to('ask-all'), ['on' => '0', 'sure' => '1'])->assertRedirect($this->to('index'))->assertSessionHasErrors('engine');
        $this->assertSame(0, AuditLog::query()->where('event', 'news_engine.settings_updated')->count());
    }

    public function test_an_order_is_written_down_before_it_is_sent_and_a_lost_answer_is_no_success(): void
    {
        // The engine obeys and its answer is lost.
        $obeyed = [];
        $log = [];
        Http::fake(['engine.test:8053/v1/story/77' => Http::response($this->waiting()), 'engine.test:8053/v1/state' => Http::response($this->state()), '*' => function (Request $r) use (&$obeyed, &$log) {
            if ($r->method() === 'GET') {
                return null;
            }
            $obeyed[] = $r->data();
            $log[] = AuditLog::query()->where('event', 'news_engine.attempt')->latest('id')->first()?->context;
            throw new ConnectionException('timed out');
        }]);
        $this->signIn($owner = $this->staff(Role::Owner));
        $says = fn (string $what) => 'We do not know whether this was saved. Look at the '.$what.' again when the engine answers.';
        $error = fn ($answer) => (string) $answer->assertSessionHasErrors('engine')->assertSessionMissing('message')->baseResponse->getSession()->get('errors')->first('engine');
        $this->assertStringEndsWith($says('switch'), $error($this->put($this->to('ask-all'), ['on' => '0', 'sure' => '1'])));
        $this->assertStringEndsWith($says('switch'), $error($this->put($this->to('settings'), ['day' => 12])));
        $this->assertStringEndsWith($says('source'), $error($this->post($this->to('source'), ['id' => 'a', 'on' => '0'])));
        $this->assertStringEndsWith($says('story'), $error($this->post($this->to('wish', 77), $this->yes())));
        $this->assertSame([['ask_all' => false], ['day' => 12], ['off' => ['old-one', 'a']]], array_slice($obeyed, 0, 3));
        $this->assertSame(['{"ask_all":false}', '{"day":12}'], [$log[0]['settings'] ?? null, $log[1]['settings'] ?? null]);
        $this->assertSame([static::ENGINE[1], 'a', 'send'], [$log[0]['engine'] ?? null, $log[2]['source'] ?? null, $log[3]['what'] ?? null]);
        // The attempt is no order that was carried out, and above all no yes.
        $this->assertSame([4, 4], [AuditLog::query()->where('event', 'news_engine.attempt')->where('user_id', $owner->id)->count(), AuditLog::query()->where('event', 'like', 'news_engine.%')->count()]);
    }

    public function test_a_plain_no_of_the_engine_is_shown_as_it_is(): void
    {
        Http::fake(['engine.test:8053/v1/settings' => Http::response(['error' => 'day is too high'], 422)]);
        $answer = $this->signIn($this->staff(Role::Owner))->put($this->to('settings'), ['day' => 12])->assertSessionHasErrors('engine');
        $this->assertSame('The engine says: day is too high.', $answer->baseResponse->getSession()->get('errors')->first('engine'));
        $this->assertSame(1, AuditLog::query()->where('event', 'like', 'news_engine.%')->count());
    }
}
