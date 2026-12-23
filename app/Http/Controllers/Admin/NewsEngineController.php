<?php

namespace App\Http\Controllers\Admin;

use App\Services\AuditLogger;
use App\Services\NewsEngine\EngineTrouble;
use App\Services\NewsEngine\NewsEngine;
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
 */
class NewsEngineController
{
    public function __construct(private readonly NewsEngine $engine, private readonly AuditLogger $audit) {}

    public function index(): View
    {
        Gate::authorize('newsroom.ai_manage');
        try {
            return view('admin.news-engine.index', ['state' => $this->engine->state(), 'trouble' => null]);
        } catch (EngineTrouble $e) {
            return view('admin.news-engine.index', ['state' => null, 'trouble' => $e->getMessage()]);
        }
    }

    public function sources(): View
    {
        Gate::authorize('newsroom.ai_manage');
        try {
            return view('admin.news-engine.sources', ['sources' => $this->engine->sources(), 'trouble' => null]);
        } catch (EngineTrouble $e) {
            return view('admin.news-engine.sources', ['sources' => [], 'trouble' => $e->getMessage()]);
        }
    }

    public function story(int $event): View|RedirectResponse
    {
        Gate::authorize('newsroom.ai_manage');
        try {
            return view('admin.news-engine.story', ['story' => $this->engine->story($event)]);
        } catch (EngineTrouble $e) {
            abort_if($e->status === 404, 404);

            return redirect()->route('admin.news-engine.index')->withErrors(['engine' => $e->getMessage()]);
        }
    }

    /** The drawn cover as readers would see it; drawn on the fly, nothing is stored. */
    public function cover(Request $request): Response
    {
        Gate::authorize('newsroom.ai_manage');
        $data = $request->validate(['headline' => ['required', 'string', 'max:160'], 'desk' => ['required', Rule::in(array_keys(StoryCover::DESKS))]]);
        abort_unless(StoryCover::drawable($data['headline']), 404);

        return response(StoryCover::png($data['headline'], $data['desk']), 200, ['Content-Type' => 'image/png', 'Cache-Control' => 'private, max-age=3600']);
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        Gate::authorize('newsroom.ai_manage');
        $data = $request->validate([
            'collect' => ['sometimes', 'boolean'], 'write' => ['sometimes', 'boolean'], 'photos' => ['sometimes', 'boolean'], 'drawn' => ['sometimes', 'boolean'], 'publish' => ['sometimes', 'boolean'], 'follow' => ['sometimes', 'boolean'],
            'day' => ['required', 'integer', 'min:1', 'max:100'],
            'desks' => ['sometimes', 'array', 'max:20'],
            'desks.*.on' => ['required', 'boolean'],
            'desks.*.aim' => ['required', 'integer', 'min:1', 'max:100'],
            'desks.*.most' => ['required', 'integer', 'min:0', 'max:100'],
        ]);
        $change = [];
        foreach (['collect', 'write', 'photos', 'drawn', 'publish', 'follow'] as $switch) {
            if (array_key_exists($switch, $data)) {
                $change[$switch] = $request->boolean($switch);
            }
        }
        $change['day'] = (int) $data['day'];
        foreach ($data['desks'] ?? [] as $desk => $values) {
            $change['desks'][$desk] = ['on' => (bool) $values['on'], 'aim' => (int) $values['aim'], 'most' => (int) $values['most']];
        }

        return $this->order(fn () => $this->engine->settings($change), 'news_engine.settings_updated', ['settings' => (string) json_encode($change)], 'Saved. The engine follows within a minute.');
    }

    public function wish(Request $request, int $event): RedirectResponse
    {
        Gate::authorize('newsroom.ai_manage');
        $what = $request->validate(['what' => ['required', Rule::in(['yes', 'no', 'again'])]])['what'];

        return $this->order(fn () => $this->engine->wish($event, $what), 'news_engine.wish', ['story' => $event, 'what' => $what], match ($what) {
            'yes' => 'The engine will write this story next. It still has to pass every check.',
            'no' => 'The engine will leave this story out.',
            default => 'The engine will write this story again.',
        });
    }

    public function source(Request $request): RedirectResponse
    {
        Gate::authorize('newsroom.ai_manage');
        $data = $request->validate(['id' => ['required', 'string', 'max:120'], 'on' => ['required', 'boolean']]);
        $on = $request->boolean('on');

        return $this->order(function () use ($data, $on) {
            $off = array_values(array_filter((array) ($this->engine->state()['settings']['off'] ?? []), fn ($id) => $id !== $data['id']));
            $this->engine->settings(['off' => $on ? $off : [...$off, $data['id']]]);
        }, 'news_engine.source', ['source' => $data['id'], 'on' => $on ? 'yes' : 'no'], $on ? 'This source is read again.' : 'This source is not read any more.');
    }

    /** @param  array<string, mixed>  $detail */
    private function order(callable $send, string $event, array $detail, string $done): RedirectResponse
    {
        try {
            $send();
        } catch (EngineTrouble $e) {
            return back()->withErrors(['engine' => $e->getMessage()]);
        }
        $this->audit->record($event, 'News engine', $detail);

        return back()->with('message', $done);
    }
}
