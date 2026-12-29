<?php

namespace App\Http\Controllers\Admin;

use App\Models\Media;
use App\Services\AuditLogger;
use App\Services\NewsEngine\EngineTrouble;
use App\Services\NewsEngine\NewsEngine;
use App\Services\Newsroom\AskFirst;
use App\Services\Newsroom\DrawnCovers;
use App\Services\Newsroom\NewsroomAccount;
use App\Services\Newsroom\TransferProof;
use App\Support\StoryCover;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The owner's screen for the news engine: what it does now, its switches, the numbers per desk, its sources, and yes or
 * no to single stories. Permission newsroom.ai_manage (owner, administrator). A yes never goes around a check.
 *
 * The football engine has the same pages at addresses of its own. The address alone says which engine is meant: nothing in
 * the form does, and every audit entry names it (TransferProof believes a yes only for that engine).
 */
class NewsEngineController
{
    public function __construct(private readonly AuditLogger $audit, private readonly NewsroomAccount $account) {}

    /** The engine of this address, for those who may see it. A football engine that the server does not have is no page. */
    private function engine(): NewsEngine
    {
        Gate::authorize('newsroom.ai_manage');
        $engine = new NewsEngine(request()->routeIs('admin.football-engine.*') ? NewsEngine::FOOTBALL : NewsEngine::NEWS);
        abort_unless($engine->known(), 404);

        return $engine;
    }

    public function index(): View
    {
        $engine = $this->engine();
        [$state, $trouble] = [null, null];
        try {
            $state = $engine->state();
        } catch (EngineTrouble $e) {
            $trouble = $e->getMessage();
        }

        return view('admin.news-engine.index', ['engine' => $engine, 'state' => $state, 'trouble' => $trouble, 'missing' => NewsEngine::missing(), 'ask' => self::asks($engine, $state['settings'] ?? [])]);
    }

    /**
     * The switch "Ask me before every football story" as the page shows it. The football engine keeps it and so does this site
     * (AskFirst), once it can tell football's keys; the stricter of the two counts. Null: there is no such switch here.
     *
     * @param  array<string, mixed>  $settings  the engine's
     * @return array{on: bool, differ: bool, here: bool}|null
     */
    private static function asks(NewsEngine $engine, array $settings): ?array
    {
        $its = is_bool($settings['ask_all'] ?? null) ? $settings['ask_all'] : null;
        $ours = $engine->id === NewsEngine::FOOTBALL && NewsEngine::apart() ? AskFirst::on() : null;
        if ($engine->withoutFootball() || ($its === null && $ours === null)) {
            return null;
        }

        return ['on' => $its === true || $ours === true, 'differ' => $its !== null && $ours !== null && $its !== $ours, 'here' => $ours !== null];
    }

    public function sources(): View
    {
        $engine = $this->engine();
        try {
            return view('admin.news-engine.sources', ['engine' => $engine, 'sources' => $engine->sources(), 'trouble' => null]);
        } catch (EngineTrouble $e) {
            return view('admin.news-engine.sources', ['engine' => $engine, 'sources' => [], 'trouble' => $e->getMessage()]);
        }
    }

    public function story(int $event): View|RedirectResponse
    {
        $engine = $this->engine();
        try {
            $story = $engine->story($event);
            // Only a graphic of our own engine is shown here; the library holds other people's pictures too.
            $graphic = is_int($story['cover']['media'] ?? null) ? Media::query()->find($story['cover']['media']) : null;

            return view('admin.news-engine.story', ['engine' => $engine, 'story' => $story, 'graphic' => $graphic !== null && DrawnCovers::isGraphic($graphic) ? $graphic : null, 'asked' => $this->askedPicture($story)]);
        } catch (EngineTrouble $e) {
            abort_if($e->status === 404, 404);

            return redirect()->to($engine->to('index'))->withErrors(['engine' => $e->getMessage()]);
        }
    }

    /**
     * The picture that is part of the question (`ask_cover`: media_id, alt, caption, credit), from our own library with
     * the words it has there now, which are the ones readers get: a photo's words can change while a story waits, and his yes
     * is for those he sees (TransferProof::pictureSeen). Null: the engine asks about the words alone. False: it names a picture
     * that is not there, not approved or not the newsroom's, so nobody can say yes.
     *
     * @param  array<string, mixed>  $story  the engine's answer
     */
    private function askedPicture(array $story): Media|false|null
    {
        $says = $story['ask_cover'] ?? null;
        if ($says === null) {
            return null;
        }
        $media = is_array($says) && is_int($says['media_id'] ?? null)
            ? Media::query()->whereKey($says['media_id'])->where('status', Media::APPROVED)->where('uploaded_by', $this->account->find()?->id)->first() : null;

        return $media ?? false;
    }

    /** The drawn cover as readers would see it; drawn on the fly, nothing is stored. */
    public function cover(Request $request): Response
    {
        $this->engine();
        $data = $request->validate(['headline' => ['required', 'string', 'max:160'], 'desk' => ['required', Rule::in(array_keys(StoryCover::DESKS))]]);
        abort_unless(StoryCover::drawable($data['headline']), 404);

        return response(StoryCover::png($data['headline'], $data['desk']), 200, ['Content-Type' => 'image/png', 'Cache-Control' => 'private, max-age=3600']);
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        $engine = $this->engine();
        // Football has an engine of its own: here it can only be switched off, with a button that sends nothing else.
        $off = $engine->withoutFootball() && $request->input('football') !== null && ! $request->boolean('football');
        $data = $request->validate([
            'collect' => ['sometimes', 'boolean'], 'write' => ['sometimes', 'boolean'], 'photos' => ['sometimes', 'boolean'], 'drawn' => ['sometimes', 'boolean'], 'publish' => ['sometimes', 'boolean'], 'follow' => ['sometimes', 'boolean'], 'football' => ['sometimes', 'boolean'],
            'day' => [$off ? 'sometimes' : 'required', 'integer', 'min:1', 'max:100'],
            'desks' => ['sometimes', 'array', 'max:20'],
            'desks.*.on' => ['required', 'boolean'],
            'desks.*.aim' => ['required', 'integer', 'min:1', 'max:100'],
            'desks.*.most' => ['required', 'integer', 'min:0', 'max:100'],
        ]);
        $change = [];
        foreach (['collect', 'write', 'photos', 'drawn', 'publish', 'follow', 'football'] as $switch) {
            if (array_key_exists($switch, $data) && ($switch !== 'football' || $off || ! $engine->withoutFootball())) {
                $change[$switch] = $request->boolean($switch);
            }
        }
        if (isset($data['day'])) {
            $change['day'] = (int) $data['day'];
        }
        // The engine names its switch "ask me before every football story" as a desk too; here it has a question of its own (askAll).
        foreach (array_diff_key($data['desks'] ?? [], ['ask-all' => 1]) as $desk => $values) {
            $change['desks'][$desk] = ['on' => (bool) $values['on'], 'aim' => (int) $values['aim'], 'most' => (int) $values['most']];
        }

        return $this->order($engine, fn () => $engine->settings($change), 'news_engine.settings_updated', ['settings' => (string) json_encode($change)], 'Saved. The engine follows within a minute.');
    }

    /** The second question before football goes out without a yes. */
    public function confirmAskAll(): View|RedirectResponse
    {
        $engine = $this->engine();
        try {
            $settings = $engine->state()['settings'];
        } catch (EngineTrouble) {
            $settings = [];  // its page says what is wrong
        }

        return $settings !== [] && (self::asks($engine, $settings)['on'] ?? false)
            ? view('admin.news-engine.ask-all', ['engine' => $engine, 'publishes' => (bool) ($settings['publish'] ?? false)])
            : redirect()->to($engine->to('index'));
    }

    /** The switch "Ask me before every football story". Off counts only with the answer of the page before. */
    public function askAll(Request $request): RedirectResponse
    {
        $engine = $this->engine();
        $request->validate(['on' => ['required', 'boolean'], 'sure' => ['nullable', 'boolean']]);
        $on = $request->boolean('on');
        if ($engine->withoutFootball()) {
            return redirect()->to($engine->to('index'))->withErrors(['engine' => 'Football has an engine of its own. This switch stands on its page.']);
        }
        if (! $on && ! $request->boolean('sure')) {
            return redirect()->to($engine->to('ask-all.confirm'));
        }
        $keep = $engine->id === NewsEngine::FOOTBALL ? function (bool $on) use ($request, $engine): void {
            $was = AskFirst::on();
            AskFirst::keep($on, $request->user()?->id);
            if ($was !== $on) {
                $this->audit->record('news_engine.site_asks', $engine->word('title'), ['engine' => $engine->id, 'on' => $on ? 'yes' : 'no']);
            }
        } : null;
        if ($on && $keep !== null) {
            $keep(true);  // the stricter way at once, whether the engine hears of it or not
        }

        return $this->order($engine, function () use ($engine, $on, $keep) {
            $answer = $engine->settings(['ask_all' => $on]);
            if (! $on && $keep !== null) {
                if (($answer['settings']['ask_all'] ?? null) !== false) {
                    throw new EngineTrouble('The '.mb_strtolower($engine->word('title')).' did not say that the switch is off now.', unsure: true);
                }
                $keep(false);
            }
        }, 'news_engine.settings_updated', ['settings' => (string) json_encode(['ask_all' => $on])], 'Saved. The engine follows within a minute.',
            anyway: $on && $keep !== null && NewsEngine::apart() ? 'This website holds back every new story for Transfer Mirror from now on, until you say yes.' : null)
            ->setTargetUrl($engine->to('index'));
    }

    public function wish(Request $request, int $event): RedirectResponse
    {
        $engine = $this->engine();
        $data = $request->validate(['what' => ['required', Rule::in(['yes', 'no', 'again', 'send'])], 'text' => ['nullable', 'string', 'max:64'], 'seen' => ['nullable', 'string', 'max:64'], 'picture' => ['nullable', 'string', 'max:64']]);
        $what = $data['what'];
        $detail = ['story' => $event, 'what' => $what];
        $text = null;
        if ($what === 'send') {
            // A yes belongs to one text. The engine says which one waits now, the page said which one was read: by the engine's
            // mark, and by our own mark of the words it showed. The log keeps the second: the gate accepts no other text for
            // this yes (TransferProof).
            try {
                $story = $engine->story($event);
            } catch (EngineTrouble $e) {
                return back()->withErrors(['engine' => $e->getMessage()]);
            }
            $text = $story['ask_text'] ?? null;
            $known = array_key_exists('ask_text', $story) && array_key_exists('ask_package', $story);
            if (! $known || ! is_string($text) || $text === '' || ! is_array($story['ask_package'])) {
                return back()->withErrors(['engine' => $known ? 'No text of this story waits for your yes any more.' : 'The '.mb_strtolower($engine->word('title')).' does not say which text is waiting, so nothing was published. It needs an update first.']);
            }
            $seen = TransferProof::seen($story['ask_package']);
            if (! hash_equals($text, (string) ($data['text'] ?? '')) || ! hash_equals($seen, (string) ($data['seen'] ?? ''))) {
                return back()->withErrors(['engine' => 'The text has changed since you saw it. Please read it again.']);
            }
            $picture = $this->askedPicture($story);
            $shown = $picture instanceof Media ? TransferProof::pictureSeen($picture) : '';
            if ($picture === false || ! hash_equals($shown, (string) ($data['picture'] ?? ''))) {
                return back()->withErrors(['engine' => 'The picture has changed since you saw it. Please look at it again.']);
            }
            $detail += ['text' => $text, 'seen' => $seen] + ($picture === null ? [] : ['picture' => $shown, 'media' => $picture->id]);
        }

        return $this->order($engine, fn () => $engine->wish($event, $what, $text), 'news_engine.wish', $detail, match ($what) {
            'yes' => 'The engine will write this story next. It still has to pass every check.',
            'no' => 'The engine will leave this story out.',
            'send' => 'Your yes is sent. The engine publishes this story next, if the site takes it.',
            default => 'The engine will write this story again.',
        }, 'story');
    }

    public function source(Request $request): RedirectResponse
    {
        $engine = $this->engine();
        $data = $request->validate(['id' => ['required', 'string', 'max:120'], 'on' => ['required', 'boolean']]);
        $on = $request->boolean('on');

        return $this->order($engine, function () use ($engine, $data, $on) {
            $off = array_values(array_filter((array) ($engine->state()['settings']['off'] ?? []), fn ($id) => $id !== $data['id']));
            $engine->settings(['off' => $on ? $off : [...$off, $data['id']]]);
        }, 'news_engine.source', ['source' => $data['id'], 'on' => $on ? 'yes' : 'no'], $on ? 'This source is read again.' : 'This source is not read any more.', 'source');
    }

    /**
     * Sends an order to the engine. The log has the attempt before it goes out and `$event` once the engine has said yes: an
     * attempt with nothing after it was refused, or its answer was lost and nobody here knows whether the engine obeyed.
     *
     * @param  array<string, mixed>  $detail
     * @param  string  $look  where the page shows whether a lost order arrived
     * @param  string|null  $anyway  what holds on this site whatever the engine answers
     */
    private function order(NewsEngine $engine, callable $send, string $event, array $detail, string $done, string $look = 'switch', ?string $anyway = null): RedirectResponse
    {
        $detail = ['engine' => $engine->id] + $detail;
        // A no or "write again" takes back an earlier yes on this site at once, whether the engine hears of it or not.
        $first = in_array($detail['what'] ?? null, ['no', 'again'], true);
        $this->audit->record($first ? $event : 'news_engine.attempt', $engine->word('title'), $detail);
        try {
            $send();
        } catch (EngineTrouble $e) {
            $back = back()->withErrors(['engine' => $e->getMessage().($e->unsure ? ' We do not know whether this was saved. Look at the '.$look.' again when the engine answers.' : '')]);

            return $anyway === null ? $back : $back->with('message', $anyway);
        }
        if (! $first) {
            $this->audit->record($event, $engine->word('title'), $detail);
        }

        return back()->with('message', $done);
    }
}
