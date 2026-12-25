<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Media;
use App\Models\Setting;
use App\Models\Storyteller;
use App\Models\StorytellerStory;
use App\Notifications\NewsroomNotice;
use App\Services\Media\MalwareScanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** The form for readers, and what the office does with what arrives. */
class StorytellersDeskTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        Notification::fake();
        config(['newsroom.independent_approval' => false]);
    }

    private function sent(array $with = []): array
    {
        return $with + ['name' => 'Example Sender', 'email' => 'sender@example.invalid', 'place' => 'Example Town', 'title' => 'Example story from a reader', 'kind' => 'memory',
            'language' => 'en', 'body' => str_repeat('This is an example story for a test. ', 8), 'agree' => '1', 'adult' => '1'];
    }

    private function send(array $with = []): \Illuminate\Testing\TestResponse
    {
        return $this->from('/storytellers/tell-us-your-story')->post('/storytellers/tell-us-your-story', $this->sent($with));
    }

    private function waiting(array $with = []): StorytellerStory
    {
        $this->send($with)->assertSessionHasNoErrors();

        return StorytellerStory::query()->latest('id')->firstOrFail();
    }

    private function photo(string $name = 'example.jpg'): UploadedFile
    {
        return UploadedFile::fake()->image($name, 900, 600);
    }

    private function office(): static
    {
        return $this->signIn($this->staff(Role::Editor));
    }

    public function test_a_story_arrives_as_waiting_and_nothing_appears(): void
    {
        $editor = $this->staff(Role::Editor);
        $this->get('/storytellers/tell-us-your-story')->assertOk()->assertSee('Tell us your story')->assertSee('18 or older');
        $this->send(['picture' => $this->photo(), 'picture_alt' => 'An example picture'])->assertRedirect(route('storytellers.tell'))->assertSessionHas('story_sent');

        $story = StorytellerStory::query()->sole();
        $this->assertSame(['waiting', true, 'sender@example.invalid', null, null], [$story->status, $story->from_reader, $story->email, $story->storyteller_id, $story->published_at]);
        $this->assertNotNull($story->agreed_at);
        $this->assertNotNull($story->adult_at);
        $this->assertStringNotContainsString('example.invalid', (string) DB::table('storyteller_stories')->value('email'));
        Storage::disk('local')->assertExists($story->picture_path);
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame(0, Media::query()->count());

        $this->get('/storytellers')->assertOk()->assertDontSee('Example story from a reader');
        $this->get('/')->assertOk()->assertDontSee('/storytellers', false);
        Notification::assertSentTo($editor, NewsroomNotice::class, fn (NewsroomNotice $n) => ! str_contains($n->title.$n->url, 'Example'));
        $this->assertStringNotContainsString('example.invalid', (string) json_encode($story));
    }

    public function test_the_form_refuses_what_is_missing_wrong_or_not_agreed(): void
    {
        foreach (['name' => '', 'email' => "a@example.invalid\nBcc: b@example.invalid", 'place' => '', 'title' => "\u{200B}\u{200B}\u{200B}", 'body' => 'Too short', 'kind' => 'news', 'language' => 'xx',
            'agree' => '0', 'adult' => null] as $field => $value) {
            $this->travel(2)->hours();
            $this->send([$field => $value])->assertSessionHasErrors($field, null, 'story')->assertSessionMissing('story_sent');
        }
        $this->travel(2)->hours();
        $this->send(['name' => ['an', 'array']])->assertSessionHasErrors('name', null, 'story');
        $this->get('/storytellers/tell-us-your-story')->assertOk();
        $this->send(['body' => str_repeat('x', StorytellerStory::MOST + 1)])->assertSessionHasErrors('body', null, 'story');
        $this->send(['body' => str_repeat('Example https://example.test/buy words. ', 10)])->assertSessionHasErrors('body', null, 'story');
        $this->send(['picture' => $this->photo()])->assertSessionHasErrors('picture_alt', null, 'story');
        $this->assertSame(0, StorytellerStory::query()->count());
    }

    public function test_robots_get_a_normal_answer_and_a_story_sent_twice_is_kept_once(): void
    {
        $this->send(['website' => 'https://example.test'])->assertRedirect(route('storytellers.tell'))->assertSessionHas('story_sent');
        $this->assertSame(0, StorytellerStory::query()->count());
        $this->send()->assertSessionHas('story_sent');
        $this->send()->assertSessionHas('story_sent');
        $this->assertSame(1, StorytellerStory::query()->count());
        $limits = app('router')->getRoutes()->getByName('storytellers.send')->gatherMiddleware();
        $this->assertNotEmpty(array_filter($limits, fn ($m) => is_string($m) && str_starts_with($m, 'throttle:')));
    }

    public function test_pictures_are_checked_and_drawn_anew(): void
    {
        $svg = UploadedFile::fake()->createWithContent('example.jpg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $this->send(['picture' => $svg, 'picture_alt' => 'Example'])->assertSessionHasErrors('picture', null, 'story');
        $php = UploadedFile::fake()->createWithContent('example.jpg', '<?php echo 1;');
        $this->send(['picture' => $php, 'picture_alt' => 'Example'])->assertSessionHasErrors('picture', null, 'story');

        $photo = $this->photo();
        file_put_contents($photo->getRealPath(), '<?php hidden_example();', FILE_APPEND);
        $story = $this->waiting(['picture' => $photo, 'picture_alt' => 'Example']);
        $this->assertStringNotContainsString('hidden_example', (string) Storage::disk('local')->get($story->picture_path));

        $this->app->bind(MalwareScanner::class, fn () => new class implements MalwareScanner
        {
            public function scan(string $absolutePath): array
            {
                return ['status' => 'infected', 'detail' => 'Example-Test'];
            }
        });
        $this->travel(2)->hours();
        $this->send(['title' => 'Example with a virus', 'picture' => $this->photo(), 'picture_alt' => 'Example'])->assertSessionHasErrors('picture', null, 'story');
        $this->assertSame(1, StorytellerStory::query()->count());
    }

    public function test_the_form_has_its_own_switch_and_the_privacy_page_follows_it(): void
    {
        $this->get('/privacy')->assertOk()->assertSee('If you send us your story');
        Setting::put('features.storytellers_form', false);
        app(\App\Services\ContentCache::class)->bump();
        $this->get('/privacy')->assertOk()->assertDontSee('If you send us your story');
        $this->get('/storytellers/tell-us-your-story')->assertNotFound();
        $this->send()->assertNotFound();
        $this->get('/storytellers')->assertOk()->assertDontSee(route('storytellers.tell'), false);
    }

    public function test_the_owner_changes_both_switches_in_settings(): void
    {
        $this->signIn($this->staff(Role::Owner));
        $this->get('/admin/settings')->assertOk()->assertSee('name="features__storytellers"', false)->assertSee('name="features__storytellers_form"', false);
        $this->put('/admin/settings', ['features__storytellers' => '1', 'features__storytellers_form' => '0'])->assertSessionHasNoErrors();
        $this->assertFalse(Setting::get('features.storytellers_form'));
        $this->assertNull(Setting::get('features.storytellers'));
        $this->put('/admin/settings', [])->assertSessionHasNoErrors();
        $this->assertFalse(Setting::get('features.storytellers_form'));
        $this->assertNull(Setting::get('features.storytellers'));
    }

    public function test_only_the_owner_administrators_and_editors_may_open_it(): void
    {
        $story = $this->waiting(['picture' => $this->photo(), 'picture_alt' => 'Example']);
        $this->get('/admin/storytellers')->assertRedirect();
        foreach ([Role::Owner, Role::Administrator, Role::Editor] as $role) {
            $this->signIn($this->staff($role))->get('/admin/storytellers')->assertOk()->assertSee('Example story from a reader');
        }
        foreach ([Role::Correspondent, Role::Moderator, Role::CommercialManager] as $role) {
            $this->signIn($this->staff($role));
            foreach (['/admin/storytellers', '/admin/storytellers/stories/create', '/admin/storytellers/stories/'.$story->id, '/admin/storytellers/stories/'.$story->id.'/picture'] as $address) {
                $this->get($address)->assertForbidden();
            }
            foreach (['publish', 'unpublish', 'refuse', 'remove'] as $do) {
                $this->post('/admin/storytellers/stories/'.$story->id.'/'.$do, ['seen' => $story->fingerprint()])->assertForbidden();
            }
        }
        $this->assertSame('waiting', $story->fresh()->status);
    }

    public function test_the_office_approves_exactly_what_it_read(): void
    {
        $story = $this->waiting(['picture' => $this->photo(), 'picture_alt' => 'An example picture']);
        $this->office();
        $page = $this->get('/admin/storytellers/stories/'.$story->id)->assertOk()->assertSee('sender@example.invalid')->assertSee('Approve and publish');
        $page->assertSee('name="seen" value="'.$story->fresh()->fingerprint().'"', false);
        $this->get('/admin/storytellers/stories/'.$story->id.'/picture')->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $seen = $story->fresh()->fingerprint();

        DB::table('storyteller_stories')->where('id', $story->id)->update(['body' => 'Changed meanwhile.']);
        $this->post('/admin/storytellers/stories/'.$story->id.'/publish', ['seen' => $seen])->assertSessionHasErrors();
        $this->assertSame('waiting', $story->fresh()->status);

        $this->post('/admin/storytellers/stories/'.$story->id.'/publish', ['seen' => $story->fresh()->fingerprint()])->assertSessionHasNoErrors();
        $story->refresh();
        $this->assertSame(['published', 'Example Sender', 'example-sender', 'example-story-reader'], [$story->status, $story->storyteller->name, $story->storyteller->slug, $story->slug]);
        $this->assertSame([null, null], [$story->name, $story->picture_path]);
        $this->assertTrue($story->photo()?->isPublic());
        $this->assertSame([], Storage::disk('local')->allFiles('storytellers'));
        auth()->logout();
        $this->get($story->url())->assertOk()->assertSee('Changed meanwhile.')->assertSee('alt="An example picture"', false)->assertDontSee('example.invalid');
        $this->get('/storytellers')->assertOk()->assertDontSee('example.invalid');
        $this->assertTrue(AuditLog::query()->where('event', 'storytellers.published')->exists());
        $this->assertStringNotContainsString('example.invalid', (string) json_encode(AuditLog::query()->get()));
    }

    public function test_the_office_adds_edits_unpublishes_and_shows_a_story_again(): void
    {
        $this->office();
        $this->get('/admin/storytellers/stories/create')->assertOk();
        $new = ['name' => 'Example Teller', 'place' => 'Example City', 'title' => 'Example office story', 'body' => 'Example text.', 'kind' => 'folktale', 'language' => 'en',
            'youtube' => 'https://youtu.be/aqz-KE-bpKQ', 'summary' => 'Example summary'];
        $this->post('/admin/storytellers/stories', ['youtube' => 'https://example.test/video'] + $new)->assertSessionHasErrors('youtube');
        $this->post('/admin/storytellers/stories', $new)->assertSessionHasNoErrors();
        $story = StorytellerStory::query()->sole();
        $this->assertSame(['draft', 'aqz-KE-bpKQ', false], [$story->status, $story->youtube_id, $story->from_reader]);
        $this->post('/admin/storytellers/stories/'.$story->id.'/publish', ['seen' => $story->fingerprint()])->assertSessionHasNoErrors();
        $story->refresh();
        $first = $story->published_at;
        $url = $story->url();

        // A change to a story on the site shows at once, and its address stays.
        $edit = ['storyteller_id' => $story->storyteller_id, 'title' => 'Example new title', 'seen' => $story->fingerprint(), 'picture' => $this->photo(), 'picture_alt' => 'Example'] + $new;
        $this->put('/admin/storytellers/stories/'.$story->id, $edit)->assertSessionHasNoErrors();
        $this->put('/admin/storytellers/stories/'.$story->id, $edit)->assertSessionHasErrors('seen');
        $this->assertSame($url, $story->fresh()->url());
        $this->assertNotNull($story->fresh()->photo());
        $this->get($url)->assertOk()->assertSee('Example new title');

        $this->travel(1)->days();
        $this->post('/admin/storytellers/stories/'.$story->id.'/unpublish')->assertSessionHasNoErrors();
        $this->get($url)->assertNotFound();
        $this->post('/admin/storytellers/stories/'.$story->id.'/publish', ['seen' => $story->fresh()->fingerprint()])->assertSessionHasNoErrors();
        $this->assertTrue($first->equalTo($story->fresh()->published_at));

        $person = $story->fresh()->storyteller;
        $this->get('/admin/storytellers/people/'.$person->id)->assertOk();
        $this->put('/admin/storytellers/people/'.$person->id, ['name' => 'Example Teller', 'slug' => 'tell-us-your-story'])->assertSessionHasErrors('slug');
        $this->put('/admin/storytellers/people/'.$person->id, ['name' => 'Example Teller', 'slug' => 'example-teller', 'about' => 'Example words.', 'portrait' => $this->photo('face.jpg')])->assertSessionHasNoErrors();
        $this->assertTrue($person->fresh()->portrait->isPublic());
        $this->get($person->url())->assertOk()->assertSee('Example words.');
        $this->put('/admin/storytellers/people/'.$person->id, ['name' => 'Example Teller', 'slug' => 'example-teller', 'status' => 'hidden'])->assertSessionHasNoErrors();
        $this->get($person->url())->assertNotFound();
        $this->get($url)->assertNotFound();
    }

    public function test_one_button_removes_a_story_its_picture_and_everything_about_it(): void
    {
        $story = $this->waiting(['picture' => $this->photo(), 'picture_alt' => 'Example']);
        $this->office()->post('/admin/storytellers/stories/'.$story->id.'/publish', ['seen' => $story->fingerprint()])->assertSessionHasNoErrors();
        $story->refresh();
        $url = $story->url();
        $media = $story->photo();
        $this->assertNotSame([], Storage::disk('public')->allFiles());

        $this->post('/admin/storytellers/stories/'.$story->id.'/remove')->assertSessionHasNoErrors();
        $this->get($url)->assertStatus(410);
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertFalse($media->fresh()->isPublic());
        $row = (array) DB::table('storyteller_stories')->find($story->id);
        $this->assertSame('removed', $row['status']);
        foreach (['name', 'place', 'slug', 'summary', 'body', 'email', 'picture_media_id', 'picture_alt', 'picture_credit', 'youtube_id', 'storyteller_id'] as $field) {
            $this->assertNull($row[$field], $field);
        }
        $this->assertSame('', $row['title']);
        $this->post('/admin/storytellers/stories/'.$story->id.'/publish', ['seen' => $story->fresh()->fingerprint()])->assertNotFound();
        $this->assertTrue(AuditLog::query()->where('event', 'storytellers.removed')->exists());

        // One that was never on the site leaves nothing at all.
        $this->travel(2)->hours();
        $other = $this->waiting(['title' => 'Example second story', 'picture' => $this->photo(), 'picture_alt' => 'Example']);
        $this->post('/admin/storytellers/stories/'.$other->id.'/remove')->assertSessionHasNoErrors();
        $this->assertNull($other->fresh());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_the_drawn_card_of_a_removed_story_goes_too(): void
    {
        $story = $this->waiting();
        $this->office()->post('/admin/storytellers/stories/'.$story->id.'/publish', ['seen' => $story->fingerprint()])->assertSessionHasNoErrors();
        $card = \App\Support\StoryRoom::shareImage($story->fresh())->url;
        $this->get($card)->assertOk();
        $kept = fn () => glob(\App\Services\Storytellers\StoryDesk::cards().'/'.$story->id.'-*.jpg');
        $this->assertCount(1, $kept());
        $this->post('/admin/storytellers/stories/'.$story->id.'/remove')->assertSessionHasNoErrors();
        $this->assertCount(0, $kept());
        $this->get($card)->assertNotFound();
    }

    public function test_with_a_second_person_for_every_picture_the_offices_own_waits_and_a_readers_does_not(): void
    {
        config(['newsroom.independent_approval' => true]);
        $story = $this->waiting(['picture' => $this->photo(), 'picture_alt' => 'Example']);
        $this->office()->post('/admin/storytellers/stories/'.$story->id.'/publish', ['seen' => $story->fingerprint()])->assertSessionHasNoErrors();
        $story->refresh();
        $this->assertTrue($story->photo()?->isPublic());
        $this->put('/admin/storytellers/people/'.$story->storyteller_id, ['name' => 'Example Sender', 'slug' => 'example-sender', 'portrait' => $this->photo('face.jpg')])->assertSessionHasNoErrors();
        $this->assertSame('staging', $story->fresh()->storyteller->portrait->status);
        $this->get('/admin/storytellers/people/'.$story->storyteller_id)->assertOk()->assertSee('waits for approval');
    }

    public function test_a_failed_publication_leaves_no_picture_behind(): void
    {
        $story = $this->waiting(['picture' => $this->photo(), 'picture_alt' => 'Example']);
        $waits = $story->picture_path;
        StorytellerStory::updating(fn () => throw new \RuntimeException('Example failure'));
        $this->office()->post('/admin/storytellers/stories/'.$story->id.'/publish', ['seen' => $story->fingerprint()])->assertSessionHasErrors('story');
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame([$waits], Storage::disk('local')->allFiles());
        $this->assertSame(['waiting', 0, 0], [$story->fresh()->status, Media::query()->count(), Storyteller::query()->count()]);
    }

    public function test_a_person_is_removed_with_every_story(): void
    {
        $one = $this->waiting();
        $this->office()->post('/admin/storytellers/stories/'.$one->id.'/publish', ['seen' => $one->fingerprint()]);
        $person = $one->fresh()->storyteller;
        $url = $one->fresh()->url();
        $this->put('/admin/storytellers/people/'.$person->id, ['name' => $person->name, 'slug' => $person->slug, 'portrait' => $this->photo('face.jpg')])->assertSessionHasNoErrors();
        $this->delete('/admin/storytellers/people/'.$person->id)->assertRedirect(route('admin.storytellers'));
        $this->assertSame(0, Storyteller::query()->count());
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->get($url)->assertStatus(410);
    }

    public function test_what_is_refused_or_never_answered_goes_and_so_does_the_email_address(): void
    {
        $refused = $this->waiting(['picture' => $this->photo(), 'picture_alt' => 'Example']);
        $kept = $this->waiting(['title' => 'Example approved']);
        $this->office()->post('/admin/storytellers/stories/'.$refused->id.'/refuse')->assertSessionHasNoErrors();
        $this->post('/admin/storytellers/stories/'.$kept->id.'/publish', ['seen' => $kept->fingerprint()])->assertSessionHasNoErrors();
        $this->assertSame('refused', $refused->fresh()->status);
        $this->travel(25)->hours();
        $silent = $this->waiting(['title' => 'Example never answered']);

        $this->travel(config('site.storytellers_refused_days') - 2)->days();
        $this->artisan('storytellers:prune')->assertSuccessful();
        $this->assertNotNull($refused->fresh());
        $this->travel(3)->days();
        $this->artisan('storytellers:prune')->assertSuccessful();
        $this->assertNull($refused->fresh());
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame('sender@example.invalid', $kept->fresh()->email);

        $this->travel(config('site.storytellers_email_days'))->days();
        $this->artisan('storytellers:prune')->assertSuccessful();
        $this->assertNull($kept->fresh()->email);
        $this->assertSame('published', $kept->fresh()->status);
        $this->travel(config('site.storytellers_waiting_days'))->days();
        $this->artisan('storytellers:prune')->assertSuccessful();
        $this->assertNull($silent->fresh());
        $this->assertNotNull($kept->fresh());
    }
}
