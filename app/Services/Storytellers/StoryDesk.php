<?php

namespace App\Services\Storytellers;

use App\Models\Media;
use App\Models\NewsletterSubscriber;
use App\Models\Storyteller;
use App\Models\StorytellerStory;
use App\Models\User;
use App\Services\Analytics\VisitorId;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use App\Services\NewsroomNotifier;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Everything that happens to a story of the Storytellers room. Nothing a reader sent appears before publish(), and
 * publish() takes only the text the person saw: the page carries a code of it, compared here under a lock.
 * Every change locks the person first and the story after it, and ends with arrange(): pictures are public only while
 * readers can open their page. Pictures are drawn before the change, outside its transaction (guarded), because a change
 * holds the lock of the audit log. No name, text or address of a person is written to the audit log.
 */
class StoryDesk
{
    /** More waiting stories than this and the form asks to come back later, so nobody can fill the disk. */
    public const MOST_WAITING = 500;

    /** Stories in one hour and in 24 hours from one address (an IPv6 home or phone counts as one; phones of a mobile network can share one). */
    public const PER_ADDRESS_HOUR = 6;

    public const PER_ADDRESS = 20;

    /** Stories in one hour from everybody together. */
    public const PER_HOUR = 80;

    private const HOURLY = 'storytellers:sent';

    public function __construct(private readonly StoryPictures $pictures, private readonly AuditLogger $audit, private readonly ContentCache $cache, private readonly NewsroomNotifier $notifier) {}

    /**
     * Why the form can take nothing now, asked before the picture is worked on and again before the story is kept.
     *
     * @throws ValidationException
     */
    public function mustBeOpen(string $ip): void
    {
        [$hour, $day] = self::addressKeys($ip);
        $stays = ' Your text is still on this page. Try again ';
        $why = match (true) {
            RateLimiter::tooManyAttempts($day, self::PER_ADDRESS) => self::PER_ADDRESS.' stories came from your connection today.'.$stays.self::in($day),
            RateLimiter::tooManyAttempts($hour, self::PER_ADDRESS_HOUR) => self::PER_ADDRESS_HOUR.' stories came from your connection in the last hour.'.$stays.self::in($hour),
            RateLimiter::tooManyAttempts(self::HOURLY, self::PER_HOUR) => 'Very many stories are arriving right now.'.$stays.self::in(self::HOURLY),
            StorytellerStory::query()->where('status', StorytellerStory::WAITING)->count() >= self::MOST_WAITING => 'Very many stories are waiting for us right now, and we read them first.'.$stays.'tomorrow.',
            default => null,
        };
        if ($why !== null) {
            throw ValidationException::withMessages(['body' => $why]);
        }
    }

    /** When a limit is over, in words. */
    private static function in(string $key): string
    {
        $minutes = max(1, (int) ceil(RateLimiter::availableIn($key) / 60));
        [$count, $unit] = $minutes > 90 ? [(int) ceil($minutes / 60), 'hour'] : [$minutes, 'minute'];

        return 'in '.$count.' '.$unit.($count === 1 ? '.' : 's.');
    }

    /**
     * Keeps what a reader sent, one sending at a time. Only a sending that is the same in everything is dropped (pressed
     * twice). A corrected one is kept beside the first: whoever knows a text must not be able to change what somebody else
     * sent, and the office sees that the texts are the same.
     *
     * @param  array<string, mixed>  $data
     */
    public function receive(array $data, ?string $picture, string $ip): void
    {
        try {
            Cache::lock('storytellers:receive', 30)->block(10, function () use ($data, $picture, $ip): void {
                if ($this->twice($data, $picture)) {
                    return;
                }
                $this->mustBeOpen($ip);
                DB::transaction(function () use ($data, $picture): void {
                    StorytellerStory::query()->create($data + ['status' => StorytellerStory::WAITING, 'from_reader' => true, 'agreed_at' => now(), 'adult_at' => now(), 'picture_path' => $picture,
                        'email_hash' => NewsletterSubscriber::hashEmail((string) $data['email'])]);
                    $this->pictures->settle(...array_filter([$picture]));
                });
                [$hour, $day] = self::addressKeys($ip);
                RateLimiter::hit($hour, 3600);
                RateLimiter::hit($day, 86400);
                RateLimiter::hit(self::HOURLY, 3600);
            });
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['body' => 'Many stories are arriving right now. Please press the button again in a moment.']);
        } finally {
            rescue(fn () => $this->pictures->discard(array_filter([$picture])));
        }
        rescue(fn () => $this->tellOffice());
    }

    /** @param  array<string, mixed>  $data */
    private function twice(array $data, ?string $picture): bool
    {
        $disk = Storage::disk('local');

        return StorytellerStory::query()->where('status', StorytellerStory::WAITING)->where('from_reader', true)->where('title', $data['title'])->get()
            ->contains(fn (StorytellerStory $kept) => $kept->only(array_keys($data)) === $data
                && ($kept->picture_path === null ? $picture === null : $picture !== null && $disk->exists($kept->picture_path) && $disk->checksum($kept->picture_path) === $disk->checksum($picture)));
    }

    /** @return array{string, string} one address in one hour, and in a day */
    private static function addressKeys(string $ip): array
    {
        $address = hash_hmac('sha256', VisitorId::network($ip), (string) config('app.key'));

        return ['storytellers:hour:'.$address, 'storytellers:day:'.$address];
    }

    /** One notice an hour at most, and only when stories came that the office was not told about. Runs with each story and by the clock. */
    public function tellOffice(): void
    {
        $waiting = StorytellerStory::query()->where('status', StorytellerStory::WAITING)->where('from_reader', true);
        $newest = (int) $waiting->max('id');
        if ($newest <= (int) Cache::get('storytellers:told', 0) || ! Cache::add('storytellers:notice', 1, 3600)) {
            return;
        }
        Cache::forever('storytellers:told', $newest);
        $count = $waiting->count();
        $this->notifier->toAbility('storytellers.manage', 'reader_story',
            $count === 1 ? '1 story from a reader is waiting for the Storytellers room.' : $count.' stories from readers are waiting for the Storytellers room.', route('admin.storytellers'));
    }

    /**
     * Saves what the office wrote. A story that is on the site changes there at once.
     *
     * @param  array<string, mixed>  $data
     * @param  string|null  $picture  a new picture that waits on the private disk
     */
    public function save(StorytellerStory $story, array $data, ?string $picture, bool $dropPicture, ?string $seen, User $user): StorytellerStory
    {
        $new = ! $story->exists;
        $draw = [];
        if ($story->status === StorytellerStory::PUBLISHED && $story->fingerprint() === $seen) {
            $draw = $this->drawing($picture ?? ($dropPicture ? null : $story->picture_path), $data['picture_alt'], $data['picture_credit'],
                $data['storyteller_id'] === null ? null : Storyteller::query()->find($data['storyteller_id']), (string) $data['name']);
        }

        $before = null;
        $story = $this->guarded($picture, function (array $ready) use ($story, $data, $picture, $dropPicture, $seen, $user, $new, &$before): StorytellerStory {
            if (! $new) {
                $story = $this->locked($story, $seen);
                $before = $story->storyteller;
            }
            $story->fill($data);
            $person = $story->storyteller_id === $before?->id ? $before : Storyteller::query()->whereKey($story->storyteller_id)->lockForUpdate()->first();
            if ($person === null && $story->storyteller_id !== null) {
                throw ValidationException::withMessages(['storyteller_id' => 'This person was removed a moment ago. Choose who tells the story again.']);
            }
            $story->setRelation('storyteller', $person);
            if ($picture !== null || $dropPicture) {
                $this->dropPicture($story);
                $story->forceFill(['picture_path' => $picture, 'picture_by' => $picture === null ? null : $user->id]);
            }
            if ($story->status === StorytellerStory::PUBLISHED) {
                $this->mustBeComplete($story);
                $this->givePerson($story);
            }
            if ($story->slug !== null && $story->isDirty('storyteller_id')) {
                $story->slug = $story->freeSlug(); // it moved to another person, who may have a story at this address
            }
            $story->save();
            $this->arrange($story->storyteller, $user, $ready);
            if ($before !== null && $before->id !== $story->storyteller_id) {
                $this->left($before, $user);
            }
            $this->audit->record($new ? 'storytellers.created' : 'storytellers.edited', $story, [], $user);
            $this->cache->bump();

            return $story->refresh();
        }, $user, $draw);
        $this->show($story->storyteller, $user);

        return $story->refresh();
    }

    public function publish(StorytellerStory $story, string $seen, User $user): StorytellerStory
    {
        $draw = $story->fingerprint() === $seen && $story->missing() === [] ? $this->drawing($story->picture_path, $story->picture_alt, $story->picture_credit, $story->storyteller, $story->teller()) : [];
        $story = $this->guarded(null, function (array $ready) use ($story, $seen, $user): StorytellerStory {
            $story = $this->locked($story, $seen);
            $this->mustBeComplete($story);
            $this->givePerson($story);
            $story->slug ??= $story->freeSlug();
            $story->forceFill(['status' => StorytellerStory::PUBLISHED, 'published_at' => $story->published_at ?? now(),
                'decided_at' => $story->decided_at ?? now(), 'decided_by' => $user->id])->save();
            $this->arrange($story->storyteller, $user, $ready);
            $this->audit->record('storytellers.published', $story, [], $user);
            $this->cache->bump();

            return $story->refresh();
        }, $user, $draw);
        $this->show($story->storyteller, $user);

        return $story->refresh();
    }

    public function unpublish(StorytellerStory $story, User $user): void
    {
        $this->guarded(null, function () use ($story, $user): void {
            $story = $this->locked($story);
            abort_unless($story->status === StorytellerStory::PUBLISHED, 404);
            $story->update(['status' => StorytellerStory::DRAFT]);
            $this->arrange($story->storyteller, $user);
            $this->audit->record('storytellers.unpublished', $story, [], $user);
            $this->cache->bump();
        });
    }

    /**
     * They stay in the office until the clean-up deletes them, so a mistake can still be put right.
     *
     * @param  list<int>  $ids
     * @return int how many were still waiting and are refused now
     */
    public function refuse(array $ids, User $user): int
    {
        return DB::transaction(function () use ($ids, $user): int {
            $stories = StorytellerStory::query()->whereKey($ids)->where('status', StorytellerStory::WAITING)->orderBy('id')->lockForUpdate()->get();
            foreach ($stories as $story) {
                $story->forceFill(['status' => StorytellerStory::REFUSED, 'decided_at' => now(), 'decided_by' => $user->id])->save();
                $this->audit->record('storytellers.refused', $story, [], $user);
            }

            return $stories->count();
        }, 3);
    }

    /**
     * Every other story that is still here from a sender of these, or with the text of one of these, wherever it is.
     *
     * @param  Collection<int, StorytellerStory>  $stories
     * @return Collection<int, StorytellerStory>
     */
    public static function others(Collection $stories): Collection
    {
        $senders = $stories->pluck('email_hash')->filter()->unique()->values()->all();
        $texts = $stories->pluck('body')->filter()->unique()->values()->all();
        if ($senders === [] && $texts === []) {
            return new Collection;
        }

        return StorytellerStory::query()->with('storyteller')->where('status', '!=', StorytellerStory::REMOVED)->whereKeyNot($stories->modelKeys())
            ->where(fn (Builder $q) => $q->whereIn('email_hash', $senders)->orWhereIn('body', $texts))->orderBy('id')->get();
    }

    /**
     * Text, names, email address and picture go at once, and the person too when no other story is left. Only a code of an
     * old address stays, so it can answer "removed".
     *
     * @param  list<int>  $also  ticked ones of others()
     * @return int how many people went too
     */
    public function remove(StorytellerStory $story, User $user, array $also = []): int
    {
        return $this->guarded(null, function () use ($story, $user, $also): int {
            // A person is locked before their stories, and people always in the same order.
            $all = self::others(new Collection([$story]))->whereIn('id', $also)->push($story)->sortBy(fn (StorytellerStory $one) => [(int) $one->storyteller_id, $one->id]);

            return $all->sum(function (StorytellerStory $one) use ($user): int {
                $one = $this->locked($one);
                $this->audit->record('storytellers.removed', $one, [], $user);

                return (int) $this->wipe($one, $user);
            });
        });
    }

    /** @param  array<string, mixed>  $data */
    public function savePerson(Storyteller $person, array $data, ?string $portrait, bool $dropPortrait, User $user): void
    {
        $draw = $portrait !== null && $person->status === Storyteller::SHOWN && ($data['status'] ?? Storyteller::SHOWN) === Storyteller::SHOWN && $this->hasPage($person)
            ? $this->portrait($portrait, (string) $data['name']) : [];
        $this->guarded($portrait, function (array $ready) use ($person, $data, $portrait, $dropPortrait, $user): void {
            $person = Storyteller::query()->whereKey($person->id)->lockForUpdate()->firstOrFail();
            $person->fill($data);
            if ($portrait !== null || $dropPortrait) {
                $this->dropPortrait($person);
                $person->forceFill(['portrait_path' => $portrait, 'portrait_by' => $portrait === null ? null : $user->id]);
            }
            $person->save();
            $this->arrange($person, $user, $ready);
            $this->audit->record('storytellers.person_edited', $person, [], $user);
            $this->cache->bump();
        }, $user, $draw);
        $this->show($person, $user);
    }

    /** @param  list<int>  $also  ticked ones of others() */
    public function removePerson(Storyteller $person, User $user, array $also = []): void
    {
        $this->guarded(null, function () use ($person, $user, $also): void {
            $person = Storyteller::query()->whereKey($person->id)->lockForUpdate()->firstOrFail();
            $this->audit->record('storytellers.person_removed', $person, [], $user);
            $stories = $person->stories()->orderBy('id')->lockForUpdate()->get();
            $more = self::others($stories)->whereIn('id', $also)->sortBy(fn (StorytellerStory $one) => [(int) $one->storyteller_id, $one->id]);
            foreach ($stories as $story) {
                $this->audit->record('storytellers.removed', $story, [], $user);
                $this->wipe($story->setRelation('storyteller', $person), $user);
            }
            if ($stories->isEmpty()) {
                $this->wipePerson($person);
            }
            foreach ($more as $story) {
                $story = $this->locked($story);
                $this->audit->record('storytellers.removed', $story, [], $user);
                $this->wipe($story, $user);
            }
        });
    }

    /**
     * What the privacy page promises (config/site.php), and the deletions a disk error interrupted. A story that cannot be
     * deleted never keeps the others.
     *
     * @return array{stories: int, people: int, emails: int, files_left: int}
     */
    public function prune(): array
    {
        $stories = 0;
        foreach (self::due(StorytellerStory::query())->orderBy('id')->pluck('id') as $id) {
            $stories += rescue(fn (): int => $this->guarded(null, function () use ($id): int {
                $story = $this->locked(StorytellerStory::query()->findOrFail($id));
                if ($story->deletedOn()?->isPast() !== true) {
                    return 0; // somebody published it a moment ago
                }
                $this->wipe($story, null);

                return 1;
            }), 0);
        }
        $people = 0;
        foreach (Storyteller::query()->whereDoesntHave('stories')->orderBy('id')->pluck('id') as $id) {
            $people += rescue(fn (): int => $this->guarded(null, function () use ($id): int {
                $person = Storyteller::query()->whereKey($id)->lockForUpdate()->firstOrFail();

                return $person->stories()->doesntExist() && $this->left($person, null) ? 1 : 0;
            }), 0);
        }
        $emails = StorytellerStory::query()->whereNotNull('email')->where('decided_at', '<', now()->subDays((int) config('site.storytellers_email_days')))->toBase()->update(['email' => null]);
        // The code of an address stays only while the address itself is still here with another story of the same sender.
        $kept = StorytellerStory::query()->whereNotNull('email')->whereNotNull('email_hash')->distinct()->pluck('email_hash')->all();
        StorytellerStory::query()->whereNull('email')->whereNotNull('email_hash')->whereNotIn('email_hash', $kept)->toBase()->update(['email_hash' => null]);
        $this->pictures->finish();
        $done = ['stories' => $stories, 'people' => $people, 'emails' => $emails, 'files_left' => StoryPictures::leftovers()];
        if (array_sum($done) > 0) {
            $this->audit->record('storytellers.cleaned', 'Storytellers clean-up', $done);
        }

        return $done;
    }

    /** @param  Builder<StorytellerStory>  $stories  @return Builder<StorytellerStory> readers' stories whose time is over (StorytellerStory::deletedOn) */
    private static function due(Builder $stories): Builder
    {
        $before = fn (string $what) => now()->subDays((int) config('site.storytellers_'.$what.'_days'));

        return $stories->where('from_reader', true)->where(fn (Builder $q) => $q
            ->where(fn (Builder $q) => $q->where('status', StorytellerStory::WAITING)->where('created_at', '<', $before('waiting')))
            ->orWhere(fn (Builder $q) => $q->where('status', StorytellerStory::REFUSED)->where('decided_at', '<', $before('refused')))
            ->orWhere(fn (Builder $q) => $q->whereIn('status', [StorytellerStory::DRAFT, StorytellerStory::PUBLISHED])->where('off_since', '<', $before('unpublished'))));
    }

    /** The drawn preview cards, kept as the news cards are (ShareCardController). */
    public static function cards(): string
    {
        return storage_path('framework/cache/share-cards/storytellers');
    }

    /** The person first, then the story, always in this order. */
    private function locked(StorytellerStory $story, ?string $seen = null): StorytellerStory
    {
        $person = $story->storyteller_id === null ? null : Storyteller::query()->whereKey($story->storyteller_id)->lockForUpdate()->first();
        $now = StorytellerStory::query()->whereKey($story->id)->where('status', '!=', StorytellerStory::REMOVED)->lockForUpdate()->first();
        abort_if($now === null, 404);
        $now->setRelation('storyteller', $person);
        if ($now->storyteller_id !== $person?->id || ($seen !== null && ! hash_equals($now->fingerprint(), $seen))) {
            throw ValidationException::withMessages(['seen' => 'Somebody changed this story after you opened it. Nothing was saved. Read it again below.']);
        }

        return $now;
    }

    private function mustBeComplete(StorytellerStory $story): void
    {
        if (($missing = $story->missing()) !== []) {
            throw ValidationException::withMessages(['story' => 'This story still needs '.implode(', ', $missing).'.']);
        }
    }

    private function givePerson(StorytellerStory $story): void
    {
        if ($story->storyteller_id === null) {
            $person = Storyteller::query()->create(['name' => $story->name, 'place' => $story->place, 'slug' => Storyteller::freeSlug((string) $story->name)]);
            $person->forceFill(['from_reader' => $story->from_reader])->save();
            $story->storyteller()->associate($person->refresh());
        }
        $story->fill(['name' => null, 'place' => null]);
    }

    /**
     * Brings the pictures of a person and of all their stories in line with what readers can open: public files for what is
     * on the site, the private disk for the rest. The person is locked. A picture becomes public only when its copy is
     * ready; show() makes the ones that are still missing, and their stories wait for them (StorytellerStory::onSite).
     *
     * @param  array<string, Media>  $ready  library copies by the path of the waiting picture
     */
    private function arrange(?Storyteller $person, ?User $user, array $ready = []): void
    {
        if ($person === null) {
            return;
        }
        $page = $any = false;
        foreach ($person->stories()->orderBy('id')->lockForUpdate()->get() as $story) {
            $any = true;
            $story->setRelation('storyteller', $person);
            if (! in_array($story->status, [StorytellerStory::PUBLISHED, StorytellerStory::DRAFT], true)) {
                continue;
            }
            $story->forceFill($this->place('picture', $story, $story->isMeantForReaders(), $user, $ready));
            $page = $page || $story->onSite();
            $story->forceFill(['off_since' => $story->onSite() || ! $story->from_reader ? null : $story->off_since ?? now()])->save();
        }
        $person->forceFill($this->place('portrait', $person, $page, $user, $ready) + ['empty_since' => $any ? null : $person->empty_since ?? now()])->save();
        $person->unsetRelation('portrait');
    }

    /**
     * @param  'picture'|'portrait'  $name
     * @param  array<string, Media>  $ready
     * @return array<string, mixed> the columns to change
     */
    private function place(string $name, StorytellerStory|Storyteller $of, bool $public, ?User $user, array $ready): array
    {
        $path = $of->getAttribute($name.'_path');
        $by = $of->getAttribute($name.'_by');
        if ($public) {
            $media = $ready[(string) $path] ?? null;
            if ($media === null || $user === null) {
                return [];
            }
            // With a second person for every picture, nobody approves their own; a reader's has its second person here. A
            // portrait is approved in the media library only, because whoever publishes a story decides about the story.
            $this->pictures->link($media, $user, config('newsroom.independent_approval') && $by !== null && ($name === 'portrait' || $by === $user->id));
            $this->pictures->forget($path);

            return [$name.'_path' => null, $name.'_media_id' => $media->id];
        }
        $media = $of->{$name}()->first();
        if ($media === null) {
            return [];
        }
        $approved = $media->isPublic();

        return [$name.'_path' => $this->pictures->withdraw($media), $name.'_media_id' => null, $name.'_by' => $approved ? null : $by];
    }

    /** What guarded() must draw before a story's picture can be public; nothing while readers cannot open the story. @return array<string, array{string, string}> */
    private function drawing(?string $path, ?string $alt, ?string $credit, ?Storyteller $person, string $name): array
    {
        return $path === null || blank($alt) || $person?->status === Storyteller::HIDDEN ? [] : [$path => [(string) $alt, $credit ?: 'Picture: '.($person->name ?? $name)]];
    }

    /** @return array<string, array{string, string}> */
    private function portrait(string $path, string $name): array
    {
        return [$path => ['Portrait of '.$name, 'Picture: '.$name]];
    }

    private function hasPage(Storyteller $person): bool
    {
        return Storyteller::visible()->whereKey($person->id)->exists();
    }

    /**
     * After a change: brings what still waits for its public picture to the site, one story at a time, each in its own
     * short transaction. One that fails is reported and keeps waiting; the office reads it and can try again.
     */
    private function show(?Storyteller $person, User $user): void
    {
        if (($person = $person?->fresh()) === null || $person->status !== Storyteller::SHOWN) {
            return;
        }
        $bring = fn (array $draw) => rescue(fn () => $this->guarded(null, function (array $ready) use ($person, $user): void {
            $this->arrange(Storyteller::query()->whereKey($person->id)->lockForUpdate()->first(), $user, $ready);
            $this->cache->bump();
        }, $user, $draw));
        foreach ($person->stories()->where('status', StorytellerStory::PUBLISHED)->whereNotNull('picture_path')->orderBy('id')->get() as $story) {
            $bring($this->drawing($story->picture_path, $story->picture_alt, $story->picture_credit, $person, $person->name));
        }
        if ($person->portrait_path !== null && $this->hasPage($person)) {
            $bring($this->portrait($person->portrait_path, $person->name));
        }
    }

    /**
     * A person lost a story. Without any story, somebody who came with a reader's sending goes at once; somebody the
     * office made has some days (Storyteller::deletedOn).
     *
     * @return bool whether the person is deleted
     */
    private function left(Storyteller $person, ?User $user): bool
    {
        $this->arrange($person, $user);
        if ($person->stories()->exists() || (! $person->from_reader && $person->deletedOn()?->isPast() !== true)) {
            return false;
        }
        $this->wipePerson($person);

        return true;
    }

    /** @return bool whether the person went too */
    private function wipe(StorytellerStory $story, ?User $user): bool
    {
        $person = $story->storyteller;
        $this->dropPicture($story);
        $this->pictures->letGo('card', (string) $story->id);
        $this->cache->bump();
        if ($story->published_at === null || $person === null) {
            $story->delete();
        } else {
            $story->forceFill(['gone_key' => StorytellerStory::goneKey($person->slug, (string) $story->slug), 'status' => StorytellerStory::REMOVED, 'title' => '']
                + array_fill_keys(['storyteller_id', 'name', 'place', 'slug', 'summary', 'body', 'picture_alt', 'picture_credit', 'youtube_id', 'email', 'email_hash', 'agreed_at', 'adult_at', 'off_since'], null))->save();
        }
        if ($person === null) {
            return false;
        }
        if ($person->stories()->lockForUpdate()->count() > 0) {
            $this->arrange($person, $user);

            return false;
        }
        $this->wipePerson($person);

        return true;
    }

    private function wipePerson(Storyteller $person): void
    {
        $this->dropPortrait($person);
        $person->delete();
        $this->cache->bump();
    }

    private function dropPicture(StorytellerStory $story): void
    {
        $this->pictures->forget($story->picture_path);
        $this->pictures->erase($story->picture);
        $story->forceFill(['picture_path' => null, 'picture_media_id' => null, 'picture_by' => null])->unsetRelation('picture');
    }

    private function dropPortrait(Storyteller $person): void
    {
        $this->pictures->forget($person->portrait_path);
        $this->pictures->erase($person->portrait);
        $person->forceFill(['portrait_path' => null, 'portrait_media_id' => null, 'portrait_by' => null])->unsetRelation('portrait');
    }

    /**
     * Pictures first: drawing takes seconds, and nobody may wait for that. Then one transaction, and files are deleted after
     * it, when readers no longer see them. What was made and is not in use afterwards goes, also when it failed.
     *
     * @template T
     *
     * @param  string|null  $upload  a new picture on the private disk
     * @param  \Closure(array<string, Media>): T  $work
     * @param  array<string, array{string, string}>  $draw  pictures that become public: path => what it shows, credit
     * @return T
     */
    private function guarded(?string $upload, \Closure $work, ?User $user = null, array $draw = []): mixed
    {
        $ready = [];
        try {
            foreach ($user === null ? [] : $draw as $path => [$alt, $credit]) {
                $ready[$path] = $this->pictures->prepare($path, $user, $alt, $credit);
            }

            return DB::transaction(function () use ($work, $ready, $upload) {
                $result = $work($ready);
                $this->pictures->settle(...array_filter([$upload]));

                return $result;
            });
        } finally {
            rescue(fn () => $this->pictures->discard([...array_filter([$upload]), ...array_merge(...array_map(fn (Media $media) => StoryPictures::places($media->uuid), array_values($ready)))]));
        }
    }
}
