<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Media;
use App\Models\Storyteller;
use App\Models\StorytellerStory;
use App\Models\User;
use App\Notifications\NewsroomNotice;
use App\Services\Media\MalwareScanner;
use App\Services\Storytellers\StoryDesk;
use App\Support\StoryRoom;
use Illuminate\Filesystem\LocalFilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** What the independent review of the Storytellers room found: deleting, hiding, limits, repeated sendings and pictures. */
class StorytellersReviewTest extends TestCase
{
    use RefreshDatabase;

    private const FORM = '/storytellers/tell-us-your-story';

    private const DESK = '/admin/storytellers';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        Notification::fake();
        config(['newsroom.independent_approval' => false]);
    }

    private function send(array $with = [], string $from = '192.0.2.1'): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $from])->from(self::FORM)->post(self::FORM, $with + ['name' => 'Example Sender', 'email' => 'sender@example.invalid',
            'place' => 'Example Town', 'title' => 'Example story', 'kind' => 'memory', 'language' => 'en', 'body' => str_repeat('This is an example story for a test. ', 8), 'agree' => '1', 'adult' => '1']);
    }

    /** Every story of a test comes from another address, so the limits for one address do not stand in the way. */
    private int $senders = 0;

    private function waiting(array $with = []): StorytellerStory
    {
        $this->send($with, '203.0.113.'.(++$this->senders))->assertSessionHasNoErrors();

        return StorytellerStory::query()->latest('id')->firstOrFail();
    }

    private function photo(int $width = 900, int $height = 600): UploadedFile
    {
        return UploadedFile::fake()->image('example.jpg', $width, $height);
    }

    private function editor(?User $user = null): User
    {
        $this->signIn($user ??= $this->staff(Role::Editor));

        return $user;
    }

    private function publish(StorytellerStory $story): TestResponse
    {
        return $this->post(self::DESK.'/stories/'.$story->id.'/publish', ['seen' => $story->fresh()->fingerprint()]);
    }

    /** A reader's story with a picture, on the site, published by an editor who stays signed in. */
    private function onSite(array $with = []): StorytellerStory
    {
        $story = $this->waiting($with + ['picture' => $this->photo(), 'picture_alt' => 'An example picture']);
        $this->editor();
        $this->publish($story)->assertSessionHasNoErrors();

        return $story->fresh();
    }

    private function person(Storyteller $person, array $with = []): TestResponse
    {
        return $this->put(self::DESK.'/people/'.$person->id, $with + ['name' => $person->name, 'slug' => $person->slug, 'place' => $person->place, 'status' => $person->status]);
    }

    /** From now on this disk cannot delete anything. @return \Closure puts the working disk back */
    private function jam(string $name): \Closure
    {
        /** @var LocalFilesystemAdapter $works */
        $works = Storage::disk($name);
        Storage::set($name, new class($works->getDriver(), $works->getAdapter(), $works->getConfig()) extends LocalFilesystemAdapter
        {
            public function delete($paths)
            {
                throw new \RuntimeException('Example disk error');
            }

            public function deleteDirectory($directory)
            {
                throw new \RuntimeException('Example disk error');
            }
        });

        return fn () => Storage::set($name, $works);
    }

    // 1
    public function test_removing_the_last_story_removes_the_person_and_every_size_of_the_portrait(): void
    {
        $one = $this->onSite();
        $two = $this->waiting(['title' => 'Example second story']);
        $person = $one->storyteller;
        $this->put(self::DESK.'/stories/'.$two->id, ['storyteller_id' => $person->id, 'title' => $two->title, 'body' => $two->body, 'kind' => 'memory', 'language' => 'en', 'seen' => $two->fingerprint()])->assertSessionHasNoErrors();
        $this->person($person, ['portrait' => $this->photo()])->assertSessionHasNoErrors();

        $this->get(self::DESK.'/stories/'.$one->id)->assertOk()->assertDontSee('no other story');
        $this->post(self::DESK.'/stories/'.$one->id.'/remove')->assertSessionHasNoErrors();
        $this->assertNotNull($person->fresh(), 'a story is left, so the person stays');

        $this->get(self::DESK.'/stories/'.$two->id)->assertOk()->assertSee('Example Sender has no other story, so the name, the place, the portrait and the page of this person are deleted too.');
        $this->post(self::DESK.'/stories/'.$two->id.'/remove')->assertSessionHasNoErrors();
        $this->assertNull($person->fresh());
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame(0, Media::query()->where('status', '!=', Media::REJECTED)->count());
        $this->assertStringNotContainsString('Example Sender', (string) json_encode(Media::query()->get()));
    }

    // 2
    public function test_a_picture_that_cannot_be_deleted_never_keeps_the_story_on_the_site_and_is_deleted_later(): void
    {
        $story = $this->onSite();
        $url = $story->url();
        $this->assertNotNull(StoryRoom::newest());
        $repair = $this->jam('public');

        $this->post(self::DESK.'/stories/'.$story->id.'/remove')->assertRedirect(route('admin.storytellers'))->assertSessionHas('message', fn (string $m) => str_contains($m, 'could not be deleted yet'));
        $this->get($url)->assertStatus(410);
        $this->assertNull(StoryRoom::newest(), 'the kept pages were refreshed');
        $this->assertNotSame([], Storage::disk('public')->allFiles());
        $this->get(self::DESK)->assertOk()->assertSee('could not be deleted yet');
        $this->artisan('storytellers:prune')->assertSuccessful();
        $this->assertSame(1, DB::table('storyteller_leftovers')->count(), 'the site still knows which files must go');

        $repair();
        $this->post(self::DESK.'/leftovers')->assertRedirect(route('admin.storytellers'));
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame(0, DB::table('storyteller_leftovers')->count());
        $this->get(self::DESK)->assertOk()->assertDontSee('could not be deleted yet');
    }

    public function test_the_daily_clean_up_finishes_a_deletion_that_failed(): void
    {
        $story = $this->onSite();
        $repair = $this->jam('public');
        $this->delete(self::DESK.'/people/'.$story->storyteller_id)->assertRedirect(route('admin.storytellers'));
        $this->assertNotSame([], Storage::disk('public')->allFiles());
        $repair();
        $this->artisan('storytellers:prune')->assertSuccessful();
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_the_office_gets_a_sentence_and_not_an_error_page_when_something_breaks(): void
    {
        $story = $this->onSite();
        StorytellerStory::updating(fn () => throw new \RuntimeException('Example failure'));
        $this->from(self::DESK.'/stories/'.$story->id)->post(self::DESK.'/stories/'.$story->id.'/remove')
            ->assertRedirect(self::DESK.'/stories/'.$story->id)->assertSessionHasErrors(['story' => 'This did not work. Check here what is on the site, then try again.']);
        $this->assertTrue($story->fresh()->photo()?->isPublic());
        $this->assertNotSame([], Storage::disk('public')->allFiles());
    }

    // 3
    public function test_pictures_are_public_only_while_readers_can_open_the_story(): void
    {
        $story = $this->onSite();
        $person = $story->storyteller;
        $this->person($person, ['portrait' => $this->photo(700, 700)])->assertSessionHasNoErrors();
        $this->assertCount(2, Storage::disk('public')->directories('media'));

        $this->post(self::DESK.'/stories/'.$story->id.'/unpublish')->assertSessionHasNoErrors();
        $this->assertSame([], Storage::disk('public')->allFiles(), 'the picture and the portrait of a person without a page');
        $this->get(self::DESK.'/stories/'.$story->id)->assertOk()->assertSee(route('admin.storytellers.picture', $story), false);
        $this->get(self::DESK.'/stories/'.$story->id.'/picture')->assertOk();
        $this->get(self::DESK.'/people/'.$person->id)->assertOk()->assertSee(route('admin.storytellers.person.picture', $person), false);
        $this->get(self::DESK.'/people/'.$person->id.'/picture')->assertOk()->assertHeader('Content-Type', 'image/jpeg');

        $this->publish($story)->assertSessionHasNoErrors();
        $this->assertTrue($story->fresh()->photo()?->isPublic());
        $this->assertTrue($person->fresh()->portrait?->isPublic());

        $this->person($person, ['status' => 'hidden'])->assertSessionHasNoErrors();
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->person($person, ['status' => 'hidden', 'portrait' => $this->photo(800, 800)])->assertSessionHasNoErrors();
        $this->assertSame([], Storage::disk('public')->allFiles(), 'a new portrait of a hidden person');
        $this->person($person, ['status' => 'shown'])->assertSessionHasNoErrors();
        $this->assertSame(900, $story->fresh()->photo()?->width);
        $this->assertSame(800, $person->fresh()->portrait?->width);

        // Nothing of the earlier copies stays anywhere.
        $this->post(self::DESK.'/stories/'.$story->id.'/remove')->assertSessionHasNoErrors();
        $this->assertSame([], [...Storage::disk('public')->allFiles(), ...Storage::disk('local')->allFiles()]);
        auth()->logout();
        $this->get(self::DESK.'/people/'.$person->id.'/picture')->assertRedirect();
    }

    public function test_a_readers_story_off_the_site_is_deleted_after_its_days_and_the_office_sees_the_date(): void
    {
        $off = $this->onSite();
        $hidden = $this->onSite(['title' => 'Example hidden story', 'name' => 'Example Hidden']);
        $back = $this->onSite(['title' => 'Example story shown again', 'name' => 'Example Back']);
        $this->post(self::DESK.'/stories', ['name' => 'Example Office', 'title' => 'Example office draft', 'body' => 'Example.', 'kind' => 'life', 'language' => 'en'])->assertSessionHasNoErrors();
        $own = StorytellerStory::query()->where('from_reader', false)->sole();
        $this->publish($own);
        $this->post(self::DESK.'/stories/'.$own->id.'/unpublish');
        $this->post(self::DESK.'/stories/'.$off->id.'/unpublish');
        $this->person($hidden->storyteller, ['status' => 'hidden']);
        $this->post(self::DESK.'/stories/'.$back->id.'/unpublish');
        $this->publish($back);

        $days = config('site.storytellers_unpublished_days');
        $this->assertGreaterThan(0, $days);
        $date = now()->addDays($days)->format('j F Y');
        $this->get(self::DESK.'/stories/'.$off->id)->assertOk()->assertSee('It is deleted for good on '.$date);
        $this->get(self::DESK.'/stories/'.$hidden->id)->assertOk()->assertSee('It is deleted for good on '.$date);
        $this->get(self::DESK.'/stories/'.$back->id)->assertOk()->assertDontSee('It is deleted for good on');
        $this->get(self::DESK.'/stories/'.$own->id)->assertOk()->assertDontSee('It is deleted for good on');

        $this->travel($days - 1)->days();
        $this->artisan('storytellers:prune')->assertSuccessful();
        $this->assertSame(['draft', 'published'], [$off->fresh()->status, $hidden->fresh()->status]);
        $this->travel(2)->days();
        $this->artisan('storytellers:prune')->assertSuccessful();
        $this->assertSame(['removed', 'removed', 'published', 'draft'], [$off->fresh()->status, $hidden->fresh()->status, $back->fresh()->status, $own->fresh()->status]);
        $this->assertSame(['Example Back', 'Example Office'], Storyteller::query()->orderBy('name')->pluck('name')->all());

        // Also: the clean-up leaves a count in the audit log, and no words of a person.
        $log = AuditLog::query()->where('event', 'storytellers.cleaned')->latest('id')->firstOrFail();
        $this->assertSame('2', $log->context['stories']);
        $this->assertStringNotContainsString('Example', (string) json_encode($log));
    }

    // 4, and D of the second look
    public function test_one_address_can_send_only_so_many_an_hour_and_a_day(): void
    {
        $this->assertSame([6, 20], [StoryDesk::PER_ADDRESS_HOUR, StoryDesk::PER_ADDRESS], 'phones of one mobile network can share an address');
        $home = fn (int $n) => $this->send(['title' => 'Example number '.$n], '2001:db8:1:1::'.$n); // one home has many IPv6 addresses
        for ($sent = 0; $sent < StoryDesk::PER_ADDRESS;) {
            for ($n = 1; $n <= StoryDesk::PER_ADDRESS_HOUR && $sent < StoryDesk::PER_ADDRESS; $n++) {
                $home(++$sent)->assertSessionHasNoErrors();
            }
            if ($sent < StoryDesk::PER_ADDRESS) {
                $this->travel(20)->minutes();
                $home(90 + $sent)->assertSessionHasErrors(['body' => '6 stories came from your connection in the last hour. Your text is still on this page. Try again in 40 minutes.'], null, 'story')->assertSessionMissing('story_sent');
                $this->travel(41)->minutes();
            }
        }
        $this->travel(61)->minutes();
        $home(99)->assertSessionHasErrors('body', null, 'story')->assertSessionHasInput('title', 'Example number 99');
        $this->assertStringContainsString('stories came from your connection today. Your text is still on this page. Try again in 20 hours.', (string) session('errors')->getBag('story')->first('body'));
        $this->send(['title' => 'Example from the next home'], '2001:db8:1:2::1')->assertSessionHasNoErrors();
        $this->assertSame(StoryDesk::PER_ADDRESS + 1, StorytellerStory::query()->count());
        $this->travel(24)->hours();
        $home(99)->assertSessionHasNoErrors();
    }

    public function test_when_very_many_stories_arrive_the_form_stays_open_with_the_text_and_says_when_to_try_again(): void
    {
        $addresses = 0;
        while (StorytellerStory::query()->count() < StoryDesk::PER_HOUR) {
            $n = StorytellerStory::query()->count();
            $n % StoryDesk::PER_ADDRESS_HOUR !== 0 ?: $addresses++;
            $this->send(['title' => 'Example number '.$n], '192.0.2.'.$addresses)->assertSessionHasNoErrors();
        }
        $this->assertGreaterThan(10, $addresses, 'a few addresses cannot fill the hour for everybody');
        $this->travel(15)->minutes();
        $this->send(['title' => 'Example late title', 'body' => str_repeat('Example late words. ', 20)], '198.51.100.7')->assertRedirect(self::FORM);
        $this->get(self::FORM)->assertOk()->assertSee('Very many stories are arriving right now. Your text is still on this page. Try again in 45 minutes.')
            ->assertSee('Example late title')->assertSee('Example late words.')->assertSee('sender@example.invalid')->assertDontSee('Thank you. We have your story.');
        $this->assertSame(StoryDesk::PER_HOUR, StorytellerStory::query()->count());
        $this->travel(46)->minutes();
        $this->send(['title' => 'Example late title'], '198.51.100.7')->assertSessionHasNoErrors();

        // The hard ceiling: nobody can fill the disk, however many addresses they have.
        $line = (array) DB::table('storyteller_stories')->first();
        unset($line['id']);
        DB::table('storyteller_stories')->insert(array_fill(0, StoryDesk::MOST_WAITING - StorytellerStory::query()->count(), $line));
        $this->send(['title' => 'Example over the ceiling'], '198.51.100.8')->assertSessionHasErrors('body', null, 'story')->assertSessionHasInput('title', 'Example over the ceiling');
        $this->assertStringContainsString('Your text is still on this page. Try again tomorrow.', (string) session('errors')->getBag('story')->first('body'));
    }

    public function test_the_office_gets_one_notice_an_hour_while_stories_wait(): void
    {
        $editor = $this->staff(Role::Editor);
        $this->send();
        $this->send(['title' => 'Example two']);
        $this->send(['title' => 'Example three']);
        $this->artisan('storytellers:tell-office')->assertSuccessful();
        Notification::assertSentToTimes($editor, NewsroomNotice::class, 1);
        $this->travel(61)->minutes();
        $this->artisan('storytellers:tell-office')->assertSuccessful();
        Notification::assertSentToTimes($editor, NewsroomNotice::class, 2);
        Notification::assertSentTo($editor, NewsroomNotice::class, fn (NewsroomNotice $n) => $n->title === '3 stories from readers are waiting for the Storytellers room.' && $n->url === route('admin.storytellers'));
        $this->travel(61)->minutes();
        $this->artisan('storytellers:tell-office')->assertSuccessful();
        Notification::assertSentToTimes($editor, NewsroomNotice::class, 2);
        $this->assertNotEmpty(array_filter(app(\Illuminate\Console\Scheduling\Schedule::class)->events(), fn ($e) => str_contains((string) $e->command, 'storytellers:tell-office')));
    }

    public function test_the_office_refuses_several_chosen_stories_at_once(): void
    {
        $published = $this->onSite();
        $a = $this->waiting(['title' => 'Example a']);
        $b = $this->waiting(['title' => 'Example b']);
        $c = $this->waiting(['title' => 'Example c']);
        $this->get(self::DESK)->assertOk()->assertSee('name="stories[]" value="'.$a->id.'"', false)->assertDontSee('name="stories[]" value="'.$published->id.'"', false);
        $this->post(self::DESK.'/refuse', ['stories' => []])->assertSessionHasErrors('stories');
        $this->post(self::DESK.'/refuse', ['stories' => [$a->id, $b->id, $published->id, 999999]])->assertSessionHasNoErrors()->assertSessionHas('message', fn (string $m) => str_starts_with($m, '2 stories refused.'));
        $this->assertSame(['refused', 'refused', 'waiting', 'published'], array_map(fn ($s) => $s->fresh()->status, [$a, $b, $c, $published]));
        $this->signIn($this->staff(Role::Correspondent))->post(self::DESK.'/refuse', ['stories' => [$c->id]])->assertForbidden();
    }

    // 5
    public function test_a_corrected_sending_reaches_the_office_and_never_replaces_the_first(): void
    {
        $first = $this->waiting(['email' => 'wrong@example.invalid']);
        $this->send(['email' => 'wrong@example.invalid'])->assertSessionHas('story_sent');
        $this->assertSame(1, StorytellerStory::query()->count(), 'pressed twice');
        $second = $this->waiting(['email' => 'right@example.invalid']);
        $third = $this->waiting(['email' => 'right@example.invalid', 'picture' => $this->photo(), 'picture_alt' => 'An example picture']);
        $this->send(['email' => 'right@example.invalid', 'picture' => $this->photo(), 'picture_alt' => 'An example picture'])->assertSessionHas('story_sent');
        $this->assertSame(3, StorytellerStory::query()->count());
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->assertSame(['wrong@example.invalid', 'right@example.invalid', 'right@example.invalid'], [$first->fresh()->email, $second->email, $third->email]);
        $this->assertNull($first->fresh()->picture_path);
        $this->editor();
        $this->get(self::DESK.'/stories/'.$third->id)->assertOk()->assertSee('The same text arrived more than once')
            ->assertSee(route('admin.storytellers.story', $first), false)->assertSee(route('admin.storytellers.story', $second), false);
    }

    // 6
    public function test_a_picture_too_long_and_narrow_is_refused_at_once(): void
    {
        $this->send(['picture' => $this->photo(400, 3000), 'picture_alt' => 'Example'])->assertSessionHasErrors(['picture' => 'This picture is too long and narrow. Cut it shorter and try again.'], null, 'story');
        // Held sideways by the phone: 3000 wide in the file, 400 wide for the reader.
        $this->send(['picture' => $this->sideways(3000, 400), 'picture_alt' => 'Example'])->assertSessionHasErrors('picture', null, 'story');
        $story = $this->onSite(['picture' => $this->sideways(1800, 700)]);
        $this->assertSame([700, 1800], [$story->photo()?->width, $story->photo()?->height]);
        $wide = $this->onSite(['title' => 'Example wide', 'picture' => $this->photo(4000, 400)]);
        $this->assertSame(2000, $wide->photo()?->width);
    }

    private function sideways(int $width, int $height): UploadedFile
    {
        $photo = $this->photo($width, $height);
        $jpeg = (string) file_get_contents($photo->getRealPath());
        $exif = "Exif\0\0MM\0*\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01\0\x06\0\0\0\0\0\0"; // orientation 6
        file_put_contents($photo->getRealPath(), substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2));

        return $photo;
    }

    // 7
    public function test_a_phone_photo_of_24_million_dots_fits_into_the_memory_of_the_site(): void
    {
        $photo = $this->sideways(5712, 4284);
        gc_collect_cycles();
        $before = memory_get_usage();
        memory_reset_peak_usage();
        $story = $this->waiting(['picture' => $photo, 'picture_alt' => 'Example']);
        $used = (memory_get_peak_usage() - $before) / 1024 ** 2;
        $this->assertLessThan(150, $used, 'the live site gives a page 256 MB (Dockerfile, PHP_MEMORY_LIMIT)');
        $size = getimagesize(Storage::disk('local')->path((string) $story->picture_path));
        $this->assertSame([1500, 2000], [$size[0], $size[1]]);

        $this->get(self::FORM)->assertOk()->assertSee('up to 10 MB and 25 megapixels');
        $this->send(['title' => 'Example larger', 'picture' => $this->photo(6000, 4200), 'picture_alt' => 'Example'])
            ->assertSessionHasErrors(['picture' => 'This picture is too large. It can have 25 megapixels at most. Choose a smaller size in your camera, or send your story without it.'], null, 'story');
    }

    // 8
    public function test_a_disk_error_after_publishing_never_erases_the_published_picture(): void
    {
        $story = $this->waiting(['picture' => $this->photo(), 'picture_alt' => 'Example']);
        $this->editor();
        $repair = $this->jam('local');
        $this->publish($story)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('published', $story->fresh()->status);
        $photo = $story->fresh()->photo();
        $this->assertNotNull($photo);
        $this->assertCount(count($photo->variants), Storage::disk('public')->allFiles('media/'.$photo->uuid));
        $repair();
        $this->artisan('storytellers:prune')->assertSuccessful();
        $this->assertSame([], Storage::disk('local')->allFiles('storytellers'));
        $this->assertNotSame([], Storage::disk('public')->allFiles());
    }

    // 9
    public function test_with_a_second_person_for_every_picture_nobody_approves_their_own(): void
    {
        config(['newsroom.independent_approval' => true]);
        $story = $this->waiting(['picture' => $this->photo(), 'picture_alt' => 'Example']);
        $other = $this->waiting(['title' => 'Example other', 'picture' => $this->photo(), 'picture_alt' => 'Example']);
        $first = $this->editor();
        foreach ([$story, $other] as $one) {
            $this->put(self::DESK.'/stories/'.$one->id, ['name' => 'Example Sender', 'title' => $one->title, 'body' => $one->body, 'kind' => 'memory', 'language' => 'en', 'picture_alt' => 'Example', 'picture' => $this->photo(1000, 700), 'seen' => $one->fingerprint()])->assertSessionHasNoErrors();
        }
        $this->publish($story)->assertSessionHasNoErrors()->assertSessionHas('message', fn (string $m) => str_contains($m, 'somebody else must approve'));
        $this->assertNull($story->fresh()->photo());
        $this->assertSame(Media::STAGING, $story->fresh()->picture?->status);
        $this->assertSame([], Storage::disk('public')->allFiles());

        $this->editor(); // somebody else
        $this->publish($other)->assertSessionHasNoErrors();
        $this->assertTrue($other->fresh()->photo()?->isPublic());

        // Approved once, it need not wait again when the story comes back.
        $this->editor($first);
        $this->post(self::DESK.'/stories/'.$other->id.'/unpublish')->assertSessionHasNoErrors();
        $this->publish($other)->assertSessionHasNoErrors();
        $this->assertTrue($other->fresh()->photo()?->isPublic());
        // One that still waits for a second person does not slip through that way.
        $this->post(self::DESK.'/stories/'.$story->id.'/unpublish')->assertSessionHasNoErrors();
        $this->publish($story)->assertSessionHasNoErrors();
        $this->assertNull($story->fresh()->photo());
    }

    // 10
    public function test_a_heart_in_the_text_does_not_cut_the_teaser(): void
    {
        $story = $this->onSite(['body' => 'We <3 Example Town, and we <b>laughed</b> a lot. '.str_repeat('Example words follow here. ', 12)]);
        $this->assertStringStartsWith('We <3 Example Town, and we <b>laughed</b> a lot. Example', $story->teaser());
        $this->assertStringEndsWith('…', $story->teaser());
        $this->assertLessThanOrEqual(181, mb_strlen($story->teaser()));
        $this->person($story->storyteller, ['about' => 'We <3 Example words. '.str_repeat('Example words follow here. ', 12)])->assertSessionHasNoErrors();
        auth()->logout();
        foreach (['/storytellers', $story->url()] as $page) {
            $this->get($page)->assertOk()->assertSee('We &lt;3 Example Town, and we &lt;b&gt;laughed&lt;/b&gt;', false)->assertDontSee('<b>laughed', false);
        }
        $this->get($story->storyteller->url())->assertOk()->assertSee('content="We &lt;3 Example words. Example words', false);
    }

    // 11
    public function test_the_office_is_told_the_truth_about_a_hidden_person(): void
    {
        $story = $this->onSite();
        $this->person($story->storyteller, ['status' => 'hidden'])->assertSessionHasNoErrors();
        $this->post(self::DESK.'/stories/'.$story->id.'/unpublish')->assertSessionHasNoErrors();
        $says = fn (string $m) => ! str_contains($m, 'is on the site') && str_contains($m, 'Example Sender is hidden');
        $this->publish($story)->assertSessionHas('message', $says);
        $this->put(self::DESK.'/stories/'.$story->id, ['storyteller_id' => $story->storyteller_id, 'title' => 'Example changed', 'body' => $story->body, 'kind' => 'memory', 'language' => 'en', 'picture_alt' => 'Example', 'seen' => $story->fresh()->fingerprint()])
            ->assertSessionHasNoErrors()->assertSessionHas('message', $says);
        $this->get(self::DESK.'/stories/'.$story->id)->assertOk()->assertDontSee('This is on the site')->assertDontSee('See it on the site')->assertSee('Hidden with the person');
        $this->get(self::DESK)->assertOk()->assertSee('Hidden with the person');
    }

    // 12
    public function test_two_overlapping_sendings_of_one_story_are_kept_once(): void
    {
        $inside = false;
        $second = function () use (&$inside): void {
            if (! $inside) {
                $inside = true;
                $this->send(['picture' => $this->photo(), 'picture_alt' => 'Example']);
            }
        };
        $this->app->bind(MalwareScanner::class, fn () => new class($second) implements MalwareScanner
        {
            public function __construct(private readonly \Closure $second) {}

            public function scan(string $absolutePath): array
            {
                ($this->second)();

                return ['status' => 'clean', 'detail' => null];
            }
        });
        $this->send(['picture' => $this->photo(), 'picture_alt' => 'Example'])->assertSessionHasNoErrors();
        $this->assertTrue($inside);
        $this->assertSame(1, StorytellerStory::query()->count());
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    // ---- The second look at the new code ----

    private function move(StorytellerStory $story, ?int $to, array $with = []): TestResponse
    {
        return $this->put(self::DESK.'/stories/'.$story->id, $with + ['storyteller_id' => $to, 'title' => $story->title, 'body' => $story->body, 'kind' => 'memory', 'language' => 'en',
            'picture_alt' => $story->picture_alt, 'seen' => $story->fresh()->fingerprint()]);
    }

    // A
    public function test_before_a_removal_the_office_sees_every_other_story_of_the_sender_and_deletes_them_in_the_same_step(): void
    {
        $gone = $this->onSite();
        $copy = $this->waiting(['email' => 'other@example.invalid', 'title' => 'Example copy']); // the same text
        $refused = $this->waiting(['email' => ' Sender@Example.invalid ', 'body' => str_repeat('Example of another text. ', 12), 'title' => 'Example refused']); // the same sender
        $this->post(self::DESK.'/stories/'.$refused->id.'/refuse');
        $stranger = $this->waiting(['email' => 'stranger@example.invalid', 'body' => str_repeat('Example of a third text. ', 12), 'title' => 'Example stranger']);
        $this->assertSame(\App\Models\NewsletterSubscriber::hashEmail('sender@example.invalid'), DB::table('storyteller_stories')->where('id', $refused->id)->value('email_hash'));

        $this->get(self::DESK.'/stories/'.$gone->id)->assertOk()->assertSee('name="also[]" value="'.$copy->id.'"', false)->assertSee('name="also[]" value="'.$refused->id.'"', false)
            ->assertDontSee('name="also[]" value="'.$stranger->id.'"', false)->assertSee('Example copy')->assertSee('Example refused');

        // One is ticked; one that has nothing to do with it is ignored.
        $this->post(self::DESK.'/stories/'.$gone->id.'/remove', ['also' => [$copy->id, $stranger->id]])->assertSessionHasNoErrors()
            ->assertSessionHas('message', fn (string $m) => str_starts_with($m, '2 stories') && ! str_contains($m, 'Everything is deleted') && str_contains($m, '1 other story from the same sender or with the same text is still here: Example refused.'));
        $this->assertSame(['removed', null, 'refused', 'waiting'], [$gone->fresh()->status, $copy->fresh()?->status, $refused->fresh()->status, $stranger->fresh()->status]);
        $this->assertNull(DB::table('storyteller_stories')->where('id', $gone->id)->value('email_hash'));

        $this->post(self::DESK.'/stories/'.$refused->id.'/remove')->assertSessionHas('message', fn (string $m) => str_ends_with($m, 'Everything is deleted.'));
        $this->assertSame([$stranger->id], StorytellerStory::query()->where('status', '!=', 'removed')->pluck('id')->all());
    }

    public function test_removing_a_person_says_what_the_same_sender_still_has_here(): void
    {
        $story = $this->onSite();
        $copy = $this->waiting(['title' => 'Example copy']);
        $person = $story->storyteller;
        $this->get(self::DESK.'/people/'.$person->id)->assertOk()->assertSee('name="also[]" value="'.$copy->id.'"', false);
        $this->delete(self::DESK.'/people/'.$person->id)->assertSessionHas('message', fn (string $m) => ! str_contains($m, 'Everything is deleted') && str_contains($m, 'Example copy'));
        $second = $this->onSite(['title' => 'Example third']);
        $this->delete(self::DESK.'/people/'.$second->storyteller_id, ['also' => [$copy->id]])->assertSessionHas('message', fn (string $m) => str_ends_with($m, 'Everything is deleted.'));
        $this->assertSame(0, StorytellerStory::query()->where('status', '!=', 'removed')->count());
    }

    public function test_the_code_of_an_address_goes_when_the_last_story_with_that_address_loses_it(): void
    {
        $decided = $this->onSite();
        $this->travel(config('site.storytellers_email_days') - 10)->days();
        $waits = $this->waiting(['title' => 'Example later']);
        $this->travel(11)->days();
        $this->artisan('storytellers:prune')->assertSuccessful();
        $code = fn (StorytellerStory $story) => DB::table('storyteller_stories')->where('id', $story->id)->value('email_hash');
        $this->assertNull($decided->fresh()->email);
        $this->assertNotNull($code($decided), 'the address is still here with the other story, so both can be found');
        $this->publish($waits)->assertSessionHasNoErrors();
        $this->travel(config('site.storytellers_email_days') + 1)->days();
        $this->artisan('storytellers:prune')->assertSuccessful();
        $this->assertSame([null, null], [$code($decided), $code($waits)]);
    }

    public function test_the_office_is_told_when_it_can_no_longer_see_who_sent_a_story(): void
    {
        $one = $this->onSite();
        $two = $this->onSite(['title' => 'Example under a pen name', 'name' => 'Example Pen']);
        $this->travel(config('site.storytellers_email_days') + 1)->days();
        $this->artisan('storytellers:prune')->assertSuccessful();
        $sentence = 'We no longer have the sender’s email address, so stories by the same person under another name cannot be listed.';
        $this->get(self::DESK.'/stories/'.$one->id)->assertOk()->assertSee($sentence);
        $this->post(self::DESK.'/stories/'.$one->id.'/remove')->assertSessionHas('message', fn (string $m) => str_contains($m, $sentence) && ! str_contains($m, 'Everything is deleted'));
        $this->delete(self::DESK.'/people/'.$two->fresh()->storyteller_id)->assertSessionHas('message', fn (string $m) => str_contains($m, $sentence) && ! str_contains($m, 'Everything is deleted'));
        $this->get('/privacy')->assertOk()->assertSee('as long as we have your address')->assertSee('Name every story you want removed');
    }

    public function test_a_portrait_that_could_not_be_prepared_is_not_called_saved_and_done(): void
    {
        $person = $this->onSite(['picture' => null])->storyteller;
        $this->person($person, ['status' => 'hidden', 'portrait' => $this->photo(700, 700)])->assertSessionHasNoErrors();
        $this->scans(fn () => throw new \RuntimeException('Example failure'));
        $this->person($person, ['status' => 'shown'])->assertSessionHasNoErrors()
            ->assertSessionHas('message', fn (string $m) => str_contains($m, 'The portrait is not on the site yet, because it could not be prepared.'));
        $this->assertNotNull($person->fresh()->portrait_path);
        $this->get(self::DESK.'/people/'.$person->id)->assertOk()->assertSee('it could not be prepared')->assertDontSee('because no story of this person is on the site');
    }

    // B
    public function test_a_readers_person_goes_with_the_portrait_when_the_last_story_moves_to_somebody_else(): void
    {
        $moves = $this->onSite();
        $first = $moves->storyteller;
        $this->person($first, ['portrait' => $this->photo(700, 700)])->assertSessionHasNoErrors();
        $stays = $this->onSite(['title' => 'Example of the other', 'name' => 'Example Other']);
        $this->get(self::DESK.'/stories/'.$moves->id)->assertOk()->assertSee('If you give this story to somebody else, Example Sender has no story left and is deleted with the portrait.');

        $this->move($moves, $stays->storyteller_id)->assertSessionHasNoErrors()->assertSessionHas('message', fn (string $m) => str_contains($m, 'Example Sender had no other story and is deleted'));
        $this->assertNull($first->fresh());
        $this->assertTrue($moves->fresh()->photo()?->isPublic());
        $this->assertCount(2, Storage::disk('public')->directories('media'), 'the two pictures, and no portrait');
        $this->assertSame(0, Media::query()->where('alt', 'Portrait of Example Sender')->count());
    }

    public function test_a_person_the_office_made_waits_a_while_for_a_story_and_the_page_says_until_when(): void
    {
        $this->editor();
        $add = fn (string $name) => $this->post(self::DESK.'/stories', ['name' => $name, 'title' => 'Example by '.$name, 'body' => 'Example.', 'kind' => 'life', 'language' => 'en'])->assertSessionHasNoErrors();
        $stories = array_map(function (string $name) use ($add): StorytellerStory {
            $add($name);
            $story = StorytellerStory::query()->latest('id')->firstOrFail();
            $this->publish($story)->assertSessionHasNoErrors();

            return $story->fresh();
        }, ['Example One', 'Example Two']);
        $one = $stories[0]->storyteller;
        $this->move($stories[0], $stories[1]->storyteller_id)->assertSessionHasNoErrors();
        $days = config('site.storytellers_empty_days');
        $this->assertGreaterThan(0, $days);
        $says = 'This person has no story. The name, the place and the portrait are deleted on '.now()->addDays($days)->format('j F Y');
        $this->get(self::DESK.'/people/'.$one->id)->assertOk()->assertSee($says);

        // A story in time keeps the person.
        $this->travel($days - 1)->days();
        $this->move($stories[0]->fresh(), $one->id)->assertSessionHasNoErrors();
        $this->move($stories[1]->fresh(), $one->id)->assertSessionHasNoErrors();
        $two = Storyteller::query()->where('name', 'Example Two')->sole();
        $this->get(self::DESK.'/people/'.$one->id)->assertOk()->assertDontSee('This person has no story.');
        $this->travel($days - 1)->days();
        $this->artisan('storytellers:prune')->assertSuccessful();
        $this->assertNotNull($two->fresh());
        $this->travel(2)->days();
        $this->artisan('storytellers:prune')->assertSuccessful();
        $this->assertNull($two->fresh());
        $this->assertNotNull($one->fresh());
    }

    public function test_the_clean_up_finds_people_without_any_story(): void
    {
        $story = $this->onSite();
        $reader = $story->storyteller;
        $this->person($reader, ['portrait' => $this->photo(700, 700)])->assertSessionHasNoErrors();
        DB::table('storyteller_stories')->delete();
        $office = Storyteller::query()->create(['name' => 'Example Office', 'slug' => 'example-office']);
        $this->artisan('storytellers:prune')->assertSuccessful();
        $this->assertNull($reader->fresh());
        $this->assertNotNull($office->fresh());
        $this->travel(config('site.storytellers_empty_days') + 1)->days();
        $this->artisan('storytellers:prune')->assertSuccessful();
        $this->assertNull($office->fresh());
    }

    // C
    public function test_showing_a_person_again_moves_the_files_and_draws_nothing_anew(): void
    {
        $story = $this->onSite();
        $this->move($this->waiting(['title' => 'Example second', 'picture' => $this->photo(1000, 700), 'picture_alt' => 'Example']), $story->storyteller_id)->assertSessionHasNoErrors();
        $second = StorytellerStory::query()->latest('id')->firstOrFail();
        $this->publish($second)->assertSessionHasNoErrors();
        $person = $story->storyteller;
        $this->person($person, ['portrait' => $this->photo(700, 700)])->assertSessionHasNoErrors();
        $sizes = fn () => collect(Storage::disk('public')->allFiles())->map(fn (string $file) => basename($file).' '.Storage::disk('public')->checksum($file))->sort()->values()->all();
        $before = $sizes();
        $variants = $story->fresh()->picture?->variants;
        $this->person($person, ['status' => 'hidden'])->assertSessionHasNoErrors();
        $this->assertSame([], $sizes());

        $drawn = 0;
        $this->scans(function () use (&$drawn): void {
            $drawn++;
        });
        $this->person($person, ['status' => 'shown'])->assertSessionHasNoErrors();
        $this->assertSame(0, $drawn);
        $this->assertSame($before, $sizes(), 'the very same files');
        $this->assertSame(array_map(fn (array $v) => [$v['format'], $v['width'], $v['height']], (array) $variants), array_map(fn (array $v) => [$v['format'], $v['width'], $v['height']], (array) $story->fresh()->picture?->variants));
        foreach ($story->fresh()->picture->variants as $variant) {
            $this->assertTrue(Storage::disk('public')->exists($variant['path']));
        }
        $this->assertTrue($person->fresh()->portrait?->isPublic());
        $this->assertCount(3, Storage::disk('local')->directories('media-staging'), 'the earlier copies are gone');
    }

    /** Calls this whenever a picture is checked, which is the first step of drawing it. */
    private function scans(\Closure $then): void
    {
        foreach (\Illuminate\Support\Facades\Route::getRoutes()->getRoutes() as $route) {
            $route->flushController(); // a route keeps its controller, and that one the earlier scanner
        }
        $this->app->bind(MalwareScanner::class, fn () => new class($then) implements MalwareScanner
        {
            public function __construct(private readonly \Closure $then) {}

            public function scan(string $absolutePath): array
            {
                ($this->then)();

                return ['status' => 'clean', 'detail' => null];
            }
        });
    }

    public function test_pictures_are_drawn_one_story_at_a_time_and_outside_every_transaction(): void
    {
        $first = $this->onSite(['picture' => null]);
        $person = $first->storyteller;
        $this->person($person, ['status' => 'hidden', 'portrait' => $this->photo(700, 700)])->assertSessionHasNoErrors();
        $stories = [];
        foreach (['Example b', 'Example c', 'Example d'] as $title) {
            $story = $this->waiting(['title' => $title, 'picture' => $this->photo(), 'picture_alt' => 'Example']);
            $this->move($story, $person->id)->assertSessionHasNoErrors();
            $this->publish($story)->assertSessionHasNoErrors();
            $stories[] = $story->fresh();
        }
        $this->assertSame([], Storage::disk('public')->allFiles());

        $outside = DB::transactionLevel();
        $levels = $shown = [];
        $this->scans(function () use (&$levels, &$shown): void {
            $levels[] = DB::transactionLevel();
            $shown[] = StorytellerStory::visible()->count();
            if (count($levels) === 2) {
                throw new \RuntimeException('Example failure');
            }
        });
        $this->person($person, ['status' => 'shown'])->assertSessionHasNoErrors()
            ->assertSessionHas('message', fn (string $m) => str_contains($m, '1 story is not on the site yet, because its picture could not be prepared.'));
        $this->assertSame([$outside], array_values(array_unique($levels)), 'nothing slow while rows are locked');
        $this->assertSame([1, 2, 2, 3], $shown, 'the one without a picture at once, each other one when its files are there');
        $this->assertTrue($person->fresh()->portrait?->isPublic());

        // The one that failed is not on the site, the office reads why, and one press puts it right.
        $this->assertFalse($stories[1]->fresh()->onSite());
        $this->get($stories[1]->url())->assertNotFound();
        $this->get(self::DESK.'/stories/'.$stories[1]->id)->assertOk()->assertSee('its picture could not be prepared')->assertSee('Try again')->assertDontSee('This is on the site');
        $this->publish($stories[1])->assertSessionHasNoErrors()->assertSessionHas('message', 'The story is on the site.');
        $this->assertTrue($stories[1]->fresh()->photo()?->isPublic());
        $this->get($stories[1]->url())->assertOk();

        $levels = [];
        $alone = $this->waiting(['title' => 'Example alone', 'name' => 'Example Alone', 'picture' => $this->photo(), 'picture_alt' => 'Example']);
        $levels = [];
        $this->publish($alone)->assertSessionHasNoErrors();
        $this->assertSame([$outside], $levels, 'also when one story is published');
    }

    // E
    public function test_files_of_a_picture_whose_library_row_could_not_be_saved_are_deleted(): void
    {
        $story = $this->waiting(['picture' => $this->photo(), 'picture_alt' => 'Example']);
        $this->editor();
        Media::creating(fn () => throw new \RuntimeException('Example failure'));
        $this->publish($story)->assertSessionHasErrors('story');
        Media::flushEventListeners();
        $this->assertSame([$story->picture_path], Storage::disk('local')->allFiles());
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame('waiting', $story->fresh()->status);
        $this->assertSame(0, DB::table('storyteller_leftovers')->count());
        $this->publish($story)->assertSessionHasNoErrors();
    }

    public function test_the_clean_up_finds_files_left_by_a_crash_and_never_those_of_somebody_else(): void
    {
        $editor = $this->editor();
        $newsroom = 'media-staging/'.\Illuminate\Support\Str::uuid().'/original.jpg';
        Storage::disk('local')->put($newsroom, 'example');
        // A crash after the picture was kept and before the story was, and one after the library copy was made.
        $pictures = app(\App\Services\Storytellers\StoryPictures::class);
        $path = $pictures->keep($this->photo(), 'picture');
        $media = $pictures->prepare($path, $editor, 'Example', 'Example');
        $this->assertCount(2, array_unique(array_map('dirname', array_filter(Storage::disk('local')->allFiles(), fn (string $file) => $file !== $newsroom))));

        $this->travel(30)->minutes();
        $this->artisan('storytellers:prune')->assertSuccessful();
        $this->assertTrue(Storage::disk('local')->exists($path), 'somebody may still be at work on it');
        $this->get(self::DESK)->assertOk()->assertDontSee('could not be deleted yet');
        $this->travel(31)->minutes();
        $this->artisan('storytellers:prune')->assertSuccessful();
        $this->assertSame([$newsroom], Storage::disk('local')->allFiles());
        $this->assertNull($media->fresh());
        $this->assertSame(0, DB::table('storyteller_leftovers')->count());

        // What was saved stays, however often the clean-up runs.
        $story = $this->onSite();
        $waits = $this->waiting(['title' => 'Example waits', 'picture' => $this->photo(), 'picture_alt' => 'Example']);
        $this->travel(3)->hours();
        $this->artisan('storytellers:prune')->assertSuccessful();
        $this->assertTrue(Storage::disk('local')->exists((string) $waits->picture_path));
        $this->assertCount(count($story->photo()->variants), Storage::disk('public')->allFiles());
        $this->get(self::DESK.'/stories/'.$waits->id.'/picture')->assertOk();
    }

    // F
    public function test_the_switch_says_what_happens_to_the_pictures(): void
    {
        $this->signIn($this->staff(Role::Owner))->get('/admin/settings')->assertOk()
            ->assertSee('The pictures stay on the server, and whoever has the exact address of a picture can still open it. To take the pictures of one person away, hide that person in Storytellers.');
    }

    // G
    public function test_publishing_never_approves_a_portrait_and_the_screen_shows_it(): void
    {
        config(['newsroom.independent_approval' => true]);
        $this->editor();
        $this->post(self::DESK.'/stories', ['name' => 'Example Teller', 'title' => 'Example', 'body' => 'Example.', 'kind' => 'life', 'language' => 'en'])->assertSessionHasNoErrors();
        $story = StorytellerStory::query()->sole();
        $this->publish($story)->assertSessionHasNoErrors();
        $person = $story->fresh()->storyteller;
        $this->person($person, ['status' => 'hidden', 'portrait' => $this->photo(700, 700)])->assertSessionHasNoErrors();
        $this->post(self::DESK.'/stories/'.$story->id.'/unpublish')->assertSessionHasNoErrors();
        DB::table('storytellers')->update(['status' => 'shown']);

        $this->editor(); // somebody else, who has not opened the person
        $this->get(self::DESK.'/stories/'.$story->id)->assertOk()->assertSee(route('admin.storytellers.person.picture', $person), false)->assertSee('portrait');
        $this->publish($story)->assertSessionHasNoErrors()->assertSessionHas('message', fn (string $m) => str_contains($m, 'The portrait is not shown yet: somebody else must approve it in the media library.'));
        $this->assertSame(Media::STAGING, $person->fresh()->portrait?->status);
        $this->assertSame([], Storage::disk('public')->allFiles());

        // And one that changed after the page was opened stops the publication.
        config(['newsroom.independent_approval' => false]);
        $this->post(self::DESK.'/stories/'.$story->id.'/unpublish')->assertSessionHasNoErrors();
        $seen = $story->fresh()->fingerprint();
        $this->person($person, ['portrait' => $this->photo(800, 800)])->assertSessionHasNoErrors();
        $this->post(self::DESK.'/stories/'.$story->id.'/publish', ['seen' => $seen])->assertSessionHasErrors('seen');
    }
}
