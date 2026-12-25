<?php

namespace App\Http\Controllers\Admin;

use App\Models\Media;
use App\Models\Storyteller;
use App\Models\StorytellerStory;
use App\Services\Storytellers\StoryDesk;
use App\Services\Storytellers\StoryPictures;
use App\Support\CommentText;
use App\Support\StoryRoom;
use App\Support\Tables;
use App\Support\YouTube;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** The office side of the Storytellers room: what readers sent, and the office's own stories and people. */
class StorytellersController
{
    public function __construct(private readonly StoryDesk $desk, private readonly StoryPictures $pictures) {}

    public function index(): View
    {
        Gate::authorize('storytellers.manage');
        if (! Tables::ready('storyteller_stories')) {
            return view('admin.storytellers.index', ['stories' => null, 'people' => collect(), 'leftovers' => 0]);
        }

        return view('admin.storytellers.index', [
            'stories' => StorytellerStory::query()->with('storyteller')->where('status', '!=', StorytellerStory::REMOVED)
                ->orderByRaw("CASE status WHEN 'waiting' THEN 0 WHEN 'draft' THEN 1 WHEN 'published' THEN 2 ELSE 3 END")->orderByDesc('id')->paginate(40),
            'people' => Storyteller::query()->withCount(['stories' => fn ($q) => $q->where('status', StorytellerStory::PUBLISHED)])->orderBy('name')->get(),
            'leftovers' => StoryPictures::leftovers(),
        ]);
    }

    public function create(): View
    {
        Gate::authorize('storytellers.manage');

        return view('admin.storytellers.story', ['story' => new StorytellerStory(['status' => StorytellerStory::DRAFT, 'kind' => 'memory', 'language' => 'en']), 'people' => $this->people(), 'lastOf' => null, 'others' => collect()]);
    }

    public function edit(StorytellerStory $story): View
    {
        Gate::authorize('storytellers.manage');
        abort_if($story->status === StorytellerStory::REMOVED, 404);

        return view('admin.storytellers.story', ['story' => $story, 'people' => $this->people(),
            'lastOf' => $story->storyteller !== null && ! $story->storyteller->stories()->whereKeyNot($story->id)->exists() ? $story->storyteller : null,
            'others' => StoryDesk::others(new Collection([$story]))]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('storytellers.manage');

        return $this->save($request, new StorytellerStory(['status' => StorytellerStory::DRAFT]));
    }

    public function update(Request $request, StorytellerStory $story): RedirectResponse
    {
        Gate::authorize('storytellers.manage');

        return $this->save($request, $story);
    }

    private function save(Request $request, StorytellerStory $story): RedirectResponse
    {
        $this->clean($request, ['name', 'place', 'title', 'summary', 'picture_alt', 'picture_credit'], ['body']);
        $data = $request->validate([
            'storyteller_id' => ['nullable', 'integer', Rule::exists('storytellers', 'id')],
            'name' => ['nullable', 'required_without:storyteller_id', 'string', 'max:80'],
            'place' => ['nullable', 'string', 'max:100'],
            'title' => ['required', 'string', 'max:160'],
            'summary' => ['nullable', 'string', 'max:300'],
            'body' => ['required', 'string', 'max:'.StorytellerStory::MOST],
            'kind' => ['required', 'string', Rule::in(array_keys(StorytellerStory::KINDS))],
            'language' => ['required', 'string', Rule::in(array_keys(StorytellerStory::LANGUAGES))],
            'youtube' => ['nullable', 'string', 'max:300', function (string $attribute, mixed $value, \Closure $fail): void {
                if (YouTube::id((string) $value) === null) {
                    $fail('Paste the address of a YouTube video, for example https://www.youtube.com/watch?v=…');
                }
            }],
            'picture' => ['nullable', 'file', 'max:20480'],
            'picture_alt' => ['nullable', 'required_with:picture', 'string', 'max:200'],
            'picture_credit' => ['nullable', 'string', 'max:160'],
            'seen' => [$story->exists ? 'required' : 'nullable', 'string', 'size:64'],
        ], [
            'name.required_without' => 'Choose who tells the story, or write the name of a new person.',
            'picture_alt.required_with' => 'Say in a few words what the picture shows.',
        ]);
        $person = isset($data['storyteller_id']) ? (int) $data['storyteller_id'] : null;
        $fields = ['storyteller_id' => $person, 'name' => $person === null ? $data['name'] : null, 'place' => $person === null ? ($data['place'] ?? null) : null,
            'youtube_id' => YouTube::id($data['youtube'] ?? null)] + collect(['title', 'summary', 'body', 'kind', 'language', 'picture_alt', 'picture_credit'])->mapWithKeys(fn (string $key) => [$key => $data[$key] ?? null])->all();

        $picture = $request->hasFile('picture') ? $this->pictures->keep($request->file('picture'), 'picture') : null;
        $before = $story->storyteller;
        $story = $this->attempt(fn () => $this->desk->save($story, $fields, $picture, $request->boolean('remove_picture'), $data['seen'] ?? null, $request->user()));
        $gone = $before !== null && $before->fresh() === null ? ' '.$before->name.' had no other story and is deleted, with the portrait.'.$this->filesLeft() : '';

        return redirect()->route('admin.storytellers.story', $story)->with('message', ($story->status === StorytellerStory::PUBLISHED ? $this->told($story, 'Saved. Readers see the change now.', 'Saved.') : 'Saved. Readers do not see it yet.').$gone);
    }

    public function publish(Request $request, StorytellerStory $story): RedirectResponse
    {
        Gate::authorize('storytellers.manage');
        $seen = (string) $request->validate(['seen' => ['required', 'string', 'size:64']])['seen'];
        $story = $this->attempt(fn () => $this->desk->publish($story, $seen, $request->user()));

        return redirect()->route('admin.storytellers.story', $story)->with('message', $this->told($story, 'The story is on the site.', 'Published.'));
    }

    /** What is true for readers now, after a change to a published story. */
    private function told(StorytellerStory $story, string $seen, string $done): string
    {
        return match (true) {
            $story->isMeantForReaders() && ! $story->onSite() => $done.' Readers do not see it yet, because its picture could not be prepared. Press “Try again” on this page.',
            ! $story->onSite() => $done.' Readers do not see it, because '.$story->teller().' is hidden. Open the person and choose “Shown” first.',
            ! StoryRoom::enabled() => $done.' Readers see it when the room is switched on.',
            default => $seen,
        }.($story->picture !== null && $story->photo() === null ? ' Its picture is not shown yet: somebody else must approve it in the media library.' : '')
            .($story->storyteller?->portrait?->status === Media::STAGING ? ' The portrait is not shown yet: somebody else must approve it in the media library.' : '');
    }

    /**
     * An error of the disk or the database is reported, and the office gets a sentence and its page back.
     *
     * @template T
     *
     * @param  \Closure(): T  $do
     * @return T
     */
    private function attempt(\Closure $do): mixed
    {
        try {
            return $do();
        } catch (ValidationException|HttpExceptionInterface|ModelNotFoundException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            throw ValidationException::withMessages(['story' => 'This did not work. Check here what is on the site, then try again.']);
        }
    }

    /** Added to a message while files of something removed are still on the disk. */
    private function filesLeft(): string
    {
        return StoryPictures::leftovers() > 0 ? ' A picture file could not be deleted yet. The site tries again every day, or press “Try again” here.' : '';
    }

    public function unpublish(Request $request, StorytellerStory $story): RedirectResponse
    {
        Gate::authorize('storytellers.manage');
        $this->attempt(fn () => $this->desk->unpublish($story, $request->user()));
        $date = $story->refresh()->deletedOn();

        return redirect()->route('admin.storytellers.story', $story)->with('message', 'The story and its picture are off the site. You can publish it again'.($date ? ' until '.$date->format('j F Y').'. After that it is deleted.' : '.').$this->filesLeft());
    }

    public function refuse(Request $request, StorytellerStory $story): RedirectResponse
    {
        Gate::authorize('storytellers.manage');
        abort_unless($this->desk->refuse([$story->id], $request->user()) === 1, 404);

        return redirect()->route('admin.storytellers')->with('message', 'Refused. It is deleted after '.config('site.storytellers_refused_days').' days.');
    }

    /** The ticked ones of the list. */
    public function refuseMany(Request $request): RedirectResponse
    {
        Gate::authorize('storytellers.manage');
        $ids = $request->validate(['stories' => ['required', 'array', 'max:100'], 'stories.*' => ['integer']], ['stories.*' => 'Tick at least one story first.'])['stories'];
        $count = $this->desk->refuse(array_map('intval', array_values($ids)), $request->user());

        return redirect()->route('admin.storytellers')->with('message', ($count === 1 ? '1 story' : $count.' stories').' refused. Deleted after '.config('site.storytellers_refused_days').' days.');
    }

    /** Tries again to delete files that could not be deleted. */
    public function leftovers(): RedirectResponse
    {
        Gate::authorize('storytellers.manage');
        $this->pictures->finish();

        return redirect()->route('admin.storytellers')->with('message', $this->filesLeft() ?: 'Every file is deleted now.');
    }

    public function remove(Request $request, StorytellerStory $story): RedirectResponse
    {
        Gate::authorize('storytellers.manage');
        [$also, $left] = $this->ticked($request, StoryDesk::others(new Collection([$story])));
        $unknown = $story->senderUnknown() ? ' '.StorytellerStory::UNKNOWN_SENDER : '';
        $people = $this->attempt(fn () => $this->desk->remove($story, $request->user(), $also));
        $what = match (true) {
            $also !== [] => (count($also) + 1).' stories'.($people > 0 ? ', their pictures and every person without another story' : ' and their pictures').' are off the site.',
            $people > 0 => 'The story, its picture and the person who told it are off the site.',
            default => 'The story and its picture are off the site.',
        };

        return redirect()->route('admin.storytellers')->with('message', $what.$left.$unknown.($this->filesLeft() ?: ($left.$unknown === '' ? ' Everything is deleted.' : '')));
    }

    /**
     * The other stories of the same sender the office ticked, and a sentence about the ones that stay.
     *
     * @param  Collection<int, StorytellerStory>  $others
     * @return array{list<int>, string}
     */
    private function ticked(Request $request, Collection $others): array
    {
        $ids = array_map('intval', array_values($request->validate(['also' => ['nullable', 'array', 'max:500'], 'also.*' => ['integer']])['also'] ?? []));
        [$also, $stay] = $others->partition(fn (StorytellerStory $other) => in_array($other->id, $ids, true));
        $titles = $stay->take(5)->map(fn (StorytellerStory $other) => $other->title)->implode(', ').($stay->count() > 5 ? ' …' : '.');

        return [array_values($also->modelKeys()), $stay->isEmpty() ? '' : ' '.($stay->count() === 1 ? '1 other story from the same sender or with the same text is' : $stay->count().' other stories from the same sender or with the same text are').' still here: '.$titles];
    }

    /** A picture that waits is on the private disk; only the office can look at it. */
    public function picture(StorytellerStory $story): StreamedResponse
    {
        Gate::authorize('storytellers.manage');

        return $this->waitingPicture($story->picture_path);
    }

    public function portrait(Storyteller $person): StreamedResponse
    {
        Gate::authorize('storytellers.manage');

        return $this->waitingPicture($person->portrait_path);
    }

    private function waitingPicture(?string $path): StreamedResponse
    {
        abort_unless($path !== null && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, 'picture.jpg', ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store']);
    }

    public function person(Storyteller $person): View
    {
        Gate::authorize('storytellers.manage');

        $stories = $person->stories()->with('storyteller')->latest('id')->get();

        return view('admin.storytellers.person', ['person' => $person, 'stories' => $stories, 'others' => StoryDesk::others($stories)]);
    }

    public function updatePerson(Request $request, Storyteller $person): RedirectResponse
    {
        Gate::authorize('storytellers.manage');
        $this->clean($request, ['name', 'place'], ['about']);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'slug' => ['required', 'string', 'max:90', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::notIn([StoryRoom::FORM_SLUG]), Rule::unique('storytellers', 'slug')->ignore($person->id)],
            'place' => ['nullable', 'string', 'max:100'],
            'about' => ['nullable', 'string', 'max:1000'],
            'status' => ['nullable', 'string', Rule::in([Storyteller::SHOWN, Storyteller::HIDDEN])],
            'portrait' => ['nullable', 'file', 'max:20480'],
        ], ['slug.*' => 'This web address cannot be used. Use small letters, numbers and hyphens, and one that nobody else has.']);
        $portrait = $request->hasFile('portrait') ? $this->pictures->keep($request->file('portrait'), 'portrait') : null;
        $this->attempt(fn () => $this->desk->savePerson($person, collect($data)->except('portrait')->filter(fn ($value, $key) => $key !== 'status' || $value !== null)->all() + ['place' => null, 'about' => null],
            $portrait, $request->boolean('remove_portrait'), $request->user()));

        $person->refresh();
        $wait = $person->status !== Storyteller::SHOWN ? 0 : $person->stories()->where('status', StorytellerStory::PUBLISHED)->whereNotNull('picture_path')->count();

        return redirect()->route('admin.storytellers.person', $person)->with('message', 'Saved.'.match ($wait) {
            0 => '',
            1 => ' 1 story is not on the site yet, because its picture could not be prepared. Press “Save” to try again.',
            default => ' '.$wait.' stories are not on the site yet, because their pictures could not be prepared. Press “Save” to try again.',
        }.($person->portraitFailed() ? ' The portrait is not on the site yet, because it could not be prepared. Press “Save” to try again.' : '').$this->filesLeft());
    }

    public function removePerson(Request $request, Storyteller $person): RedirectResponse
    {
        Gate::authorize('storytellers.manage');
        $stories = $person->stories()->get();
        [$also, $left] = $this->ticked($request, StoryDesk::others($stories));
        $unknown = $stories->contains(fn (StorytellerStory $story) => $story->senderUnknown()) ? ' '.StorytellerStory::UNKNOWN_SENDER : '';
        $this->attempt(fn () => $this->desk->removePerson($person, $request->user(), $also));

        return redirect()->route('admin.storytellers')->with('message', 'The person, every story and every picture are off the site.'.$left.$unknown.($this->filesLeft() ?: ($left.$unknown === '' ? ' Everything is deleted.' : '')));
    }

    /** @return \Illuminate\Support\Collection<int, string> */
    private function people(): \Illuminate\Support\Collection
    {
        return Storyteller::query()->orderBy('name')->pluck('name', 'id');
    }

    /**
     * @param  list<string>  $lines
     * @param  list<string>  $texts
     */
    private function clean(Request $request, array $lines, array $texts): void
    {
        foreach ([...$lines, ...$texts] as $field) {
            if (is_string($value = $request->input($field))) {
                $value = CommentText::clean($value);
                $request->merge([$field => in_array($field, $lines, true) ? trim((string) preg_replace('/\s+/u', ' ', $value)) : $value]);
            }
        }
    }
}
