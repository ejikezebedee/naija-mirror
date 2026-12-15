<?php

namespace App\Http\Controllers\Admin;

use App\Models\Article;
use App\Models\BreakingAlert;
use App\Models\Category;
use App\Models\Setting;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use App\Services\HomePage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Homepage builder (Master plan module 05) and breaking news (module 04). Editors choose the lead story,
 * the order of the top stories and of the section blocks; anything not chosen is filled automatically
 * from the latest published stories.
 */
class FrontPageController
{
    public function __construct(private readonly AuditLogger $audit, private readonly ContentCache $cache) {}

    // ---------------------------------------------------------------- homepage builder

    public function edit(): View
    {
        Gate::authorize('newsroom.manage');
        $curation = HomePage::curation();
        $recent = Article::query()->visible()->where('kind', '!=', 'podcast')->with('category')->latest('publish_at')->limit(60)->get();
        $topLevel = Category::query()->whereNull('parent_id')->orderBy('position')->get();
        $order = HomePage::configuredSections();
        $sections = $topLevel->sortBy(fn (Category $c) => ($i = array_search($c->slug, $order, true)) === false ? 1000 + $c->position : $i)->values();
        // How long each choice still holds (HomePage rule 5): the screen says "until ..., then automatic".
        $chosenAt = HomePage::chosenAt();
        $leadStory = $curation['lead_id'] ? Article::query()->visible()->find($curation['lead_id']) : null;

        return view('admin.frontpage.edit', [
            'recent' => $recent,
            'lead' => $curation['lead_id'],
            'top' => $curation['top_ids'],
            'desk' => $curation['desk_ids'],
            'sections' => $sections,
            'shownSections' => $order,
            'hidden' => $curation['hidden_sections'],
            'preview' => app(HomePage::class)->build(),
            'lastChange' => Setting::lastChange('home.top_ids') ?? Setting::lastChange('home.lead_id'),
            'leadStory' => $leadStory,
            'leadUntil' => $leadStory ? HomePage::choiceUntil($leadStory->publish_at, $chosenAt['lead']) : null,
            'pinsUntil' => $curation['top_ids'] !== [] || $curation['desk_ids'] !== [] ? HomePage::choiceUntil(null, $chosenAt['top'] ?? $chosenAt['desk']) : null,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        Gate::authorize('newsroom.manage');
        $data = $request->validate([
            'lead_id' => ['nullable', 'integer'],
            'top' => ['nullable', 'array', 'max:60'],
            'top.*' => ['nullable', 'integer', 'min:0', 'max:99'],
            'desk' => ['nullable', 'array', 'max:60'],
            'desk.*' => ['nullable', 'integer', 'min:0', 'max:99'],
            'section_order' => ['nullable', 'array'],
            'section_order.*' => ['nullable', 'integer', 'min:0', 'max:999'],
            'sections_present' => ['nullable', 'boolean'],
            'show' => ['nullable', 'array'],
            'show.*' => ['string', 'max:100'],
        ]);

        $visible = Article::query()->visible()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $lead = isset($data['lead_id']) && $data['lead_id'] ? (int) $data['lead_id'] : null;
        if ($lead !== null && ! in_array($lead, $visible, true)) {
            throw ValidationException::withMessages(['lead_id' => 'Choose a published story as the lead.']);
        }

        // Top stories: the rows given a position (1, 2, 3 ...), in that order; empty boxes are not chosen.
        $top = collect($data['top'] ?? [])->filter(fn ($pos) => $pos !== null && (int) $pos > 0)
            ->map(fn ($pos) => (int) $pos)->sort()->keys()->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => in_array($id, $visible, true) && $id !== $lead)->values()->take(HomePage::TOP_MAX)->all();

        // Nigeria & South East picks (HomePage rule 3), numbered the same way; a story is not in both lists.
        $desk = collect($data['desk'] ?? [])->filter(fn ($pos) => $pos !== null && (int) $pos > 0)
            ->map(fn ($pos) => (int) $pos)->sort()->keys()->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => in_array($id, $visible, true) && $id !== $lead && ! in_array($id, $top, true))->values()->take(HomePage::HOME_DESK_SIZE)->all();

        $slugs = Category::query()->whereNull('parent_id')->pluck('slug')->all();
        $order = collect($data['section_order'] ?? [])->filter(fn ($pos, $slug) => in_array($slug, $slugs, true) && $pos !== null)
            ->map(fn ($pos) => (int) $pos)->sort()->keys()->all();
        // Sections whose "Show" box is not ticked are hidden (only when the sections table was on the form).
        $hidden = ! empty($data['sections_present']) ? array_values(array_diff($slugs, $data['show'] ?? [])) : HomePage::curation()['hidden_sections'];

        $userId = $request->user()->id;
        Setting::put('home.lead_id', $lead, $userId);
        Setting::put('home.top_ids', $top, $userId);
        Setting::put('home.desk_ids', $desk, $userId);
        if ($order !== []) {
            Setting::put('home.sections', implode("\n", array_values(array_diff($order, $hidden))), $userId);
        }
        Setting::put('home.hidden_sections', $hidden, $userId);
        // Saving the screen renews the choices (HomePage rule 5), even when they did not change: put() leaves the time
        // alone when the value is the same.
        Setting::query()->whereIn('key', ['home.lead_id', 'home.top_ids', 'home.desk_ids'])->update(['updated_at' => now(), 'updated_by' => $userId]);
        $this->audit->record('homepage.updated', null, ['lead' => $lead, 'top' => count($top), 'desk' => count($desk), 'hidden' => count($hidden)], $request->user());
        $this->cache->bump();

        return back()->with('message', 'Front page saved. Readers see it now.');
    }

    // ---------------------------------------------------------------- breaking news

    public function breaking(): View
    {
        Gate::authorize('newsroom.manage');

        return view('admin.frontpage.breaking', [
            'active' => BreakingAlert::query()->active()->with(['article', 'creator'])->latest('starts_at')->get(),
            'recent' => BreakingAlert::query()->with(['article', 'creator'])->where(fn ($q) => $q->whereNotNull('ended_at')->orWhere('expires_at', '<=', now()))
                ->latest('starts_at')->limit(20)->get(),
            'stories' => Article::query()->visible()->latest('publish_at')->limit(40)->get(['id', 'title', 'slug', 'publish_at']),
        ]);
    }

    public function storeBreaking(Request $request): RedirectResponse
    {
        Gate::authorize('newsroom.manage');
        $data = $request->validate([
            'headline' => ['required', 'string', 'max:160'],
            'level' => ['required', Rule::in(array_keys(BreakingAlert::LEVELS))],
            'article_id' => ['nullable', 'integer', 'exists:articles,id'],
            'url' => ['nullable', 'url:https,http', 'max:500'],
            'hours' => ['required', Rule::in(array_keys(BreakingAlert::DURATIONS))],
        ], [
            'headline.required' => 'Write the breaking-news line (one short sentence).',
            'url.url' => 'The link must be a full web address starting with https://.',
        ]);
        if (! empty($data['article_id']) && ! Article::query()->visible()->whereKey($data['article_id'])->exists()) {
            throw ValidationException::withMessages(['article_id' => 'Link to a published story, or leave the story empty.']);
        }

        $alert = BreakingAlert::create([
            'headline' => $data['headline'],
            'level' => $data['level'],
            'article_id' => $data['article_id'] ?? null,
            'url' => empty($data['article_id']) ? ($data['url'] ?? null) : null,
            'starts_at' => now(),
            'expires_at' => now()->addHours((int) $data['hours']),
            'created_by' => $request->user()->id,
        ]);
        $this->audit->record('breaking.published', $alert, ['hours' => (int) $data['hours'], 'level' => $alert->level], $request->user());
        $this->cache->bump();

        return back()->with('message', 'Breaking news is on the site now, until '.$alert->expires_at->format('H:i').' UTC.');
    }

    public function endBreaking(Request $request, BreakingAlert $alert): RedirectResponse
    {
        Gate::authorize('newsroom.manage');
        if ($alert->ended_at === null) {
            $alert->forceFill(['ended_at' => now()])->save();
            $this->audit->record('breaking.ended', $alert, [], $request->user());
            $this->cache->bump();
        }

        return back()->with('message', 'Breaking news removed from the site.');
    }
}
