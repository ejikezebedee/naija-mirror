<?php

namespace App\Http\Controllers\Public;

use App\Models\Storyteller;
use App\Models\StorytellerStory;
use App\Services\Storytellers\StoryDesk;
use App\Services\Storytellers\StoryPictures;
use App\Support\CommentText;
use App\Support\ListingPaginator;
use App\Support\ShareCard;
use App\Support\ShareImage;
use App\Support\StoryRoom;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

/** The Storytellers room: people from Nigeria and abroad tell their own stories. Never part of the news. */
class StorytellersController
{
    public function index(Request $request): View
    {
        abort_unless(StoryRoom::enabled(), 404);
        $stories = ListingPaginator::for($request, StorytellerStory::visible(), 13);

        return view('storytellers.index', [
            'stories' => $stories,
            'people' => $stories->currentPage() === 1 ? Storyteller::visible()->latest('id')->limit(24)->get() : collect(),
        ]);
    }

    public function person(string $person): View
    {
        abort_unless(StoryRoom::enabled(), 404);
        $person = Storyteller::visible()->where('slug', $person)->firstOrFail();

        return view('storytellers.person', ['person' => $person, 'stories' => StorytellerStory::visible()->where('storyteller_id', $person->id)->limit(100)->get()]);
    }

    public function story(string $person, string $story): View
    {
        abort_unless(StoryRoom::enabled(), 404);
        $found = StorytellerStory::visible()->where('slug', $story)->whereHas('storyteller', fn ($q) => $q->where('slug', $person))->first();
        if ($found === null) {
            abort(StorytellerStory::query()->where('gone_key', StorytellerStory::goneKey($person, $story))->exists() ? 410 : 404);
        }

        return view('storytellers.story', [
            'story' => $found,
            'shareImage' => StoryRoom::shareImage($found),
            'more' => StorytellerStory::visible()->whereKeyNot($found->id)->limit(3)->get(),
        ]);
    }

    /** The preview picture of a story without a photograph: its title and who tells it. Only one exists for each story. */
    public function card(int $story, string $version): Response|RedirectResponse
    {
        abort_unless(StoryRoom::enabled(), 404);
        $found = StorytellerStory::visible()->findOrFail($story);
        $shared = StoryRoom::shareImage($found)->url;
        if ($shared !== route('storytellers.card', ['story' => $story, 'version' => $version])) {
            return redirect()->to($shared, 302)->withHeaders(['Cache-Control' => 'public, max-age=300', 'X-Robots-Tag' => 'noindex']);
        }
        $file = StoryDesk::cards().'/'.$story.'-'.$version.'.jpg';
        try {
            if (! is_file($file)) {
                $bytes = ShareCard::jpeg(ShareCard::clean($found->title), StoryRoom::cardLabel($found));
                File::ensureDirectoryExists(dirname($file));
                File::replace($file, $bytes);
                File::delete(array_filter(File::glob(dirname($file).'/'.$story.'-*.jpg'), fn (string $kept) => basename($kept) !== basename($file)));
            }

            return $this->picture(File::get($file), 3600);
        } catch (Throwable $e) {
            report($e);

            return $this->picture(File::get(public_path(ShareImage::DEFAULT_PATH)), 300);
        }
    }

    private function picture(string $bytes, int $seconds): Response
    {
        return response($bytes, 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'public, max-age='.$seconds, 'X-Robots-Tag' => 'noindex']);
    }

    public function tell(): View
    {
        abort_unless(StoryRoom::formOpen(), 404);

        return view('storytellers.tell');
    }

    public function send(Request $request, StoryPictures $pictures, StoryDesk $desk): RedirectResponse
    {
        abort_unless(StoryRoom::formOpen(), 404);
        // Made only when it is given: with() already writes the thank-you into the session.
        $answer = fn () => redirect()->route('storytellers.tell')->with('story_sent', true);
        // A field people never see: a robot that fills it gets the normal answer, and nothing is kept.
        if (filled($request->input('website'))) {
            return $answer();
        }

        // Cleaned first, so a name of invisible letters counts as no name, and the form never shows them again.
        foreach (['name', 'place', 'title', 'email', 'picture_alt', 'body'] as $field) {
            $value = $request->input($field);
            if (is_string($value)) {
                $value = CommentText::clean($value);
                $request->merge([$field => in_array($field, ['body', 'email'], true) ? $value : trim((string) preg_replace('/\s+/u', ' ', $value))]);
            }
        }
        $data = $request->validateWithBag('story', [
            'name' => ['required', 'string', 'min:2', 'max:80'],
            'email' => ['required', 'string', 'email:rfc', 'max:255', 'not_regex:/\s/'],
            'place' => ['required', 'string', 'max:100'],
            'title' => ['required', 'string', 'min:3', 'max:160'],
            'kind' => ['required', 'string', Rule::in(array_keys(StorytellerStory::KINDS))],
            'language' => ['required', 'string', Rule::in(array_keys(StorytellerStory::LANGUAGES))],
            'body' => ['required', 'string', 'min:200', 'max:'.StorytellerStory::MOST, function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_string($value) && CommentText::linkCount($value) > 2) {
                    $fail('Please leave website addresses out of your story.');
                }
            }],
            'picture' => ['nullable', 'file', 'max:10240'],
            'picture_alt' => ['nullable', 'required_with:picture', 'string', 'max:200'],
            'agree' => ['accepted'],
            'adult' => ['accepted'],
        ], [
            'name.required' => 'Write the name readers should see.',
            'email.*' => 'Write your email address, so we can answer you.',
            'place.required' => 'Write where you are from or where you live.',
            'title.required' => 'Give your story a title.',
            'body.required' => 'Write your story.',
            'body.min' => 'Your story is very short. Write at least :min letters.',
            'body.max' => 'Your story is too long. It can have :max letters at most.',
            'picture.*' => 'The picture could not be used. Choose a JPEG, PNG or WebP picture up to 10 MB.',
            'picture_alt.required_with' => 'Say in a few words what the picture shows.',
            'agree.accepted' => 'Tick that this is your own story and that we may publish it.',
            'adult.accepted' => 'You must be 18 or older to send a story.',
        ]);

        try {
            $desk->mustBeOpen((string) $request->ip());
            $picture = $request->hasFile('picture') ? $pictures->keep($request->file('picture'), 'picture') : null;
            $desk->receive(collect($data)->only(['name', 'place', 'title', 'kind', 'language', 'body'])->all()
                + ['email' => mb_strtolower($data['email']), 'picture_alt' => $picture === null ? null : $data['picture_alt']], $picture, (string) $request->ip());
        } catch (ValidationException $e) {
            throw $e->errorBag('story');
        }

        return $answer();
    }
}
