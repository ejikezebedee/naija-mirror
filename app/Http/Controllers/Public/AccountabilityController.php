<?php

namespace App\Http\Controllers\Public;

use App\Models\Article;
use App\Models\BudgetLine;
use App\Models\Category;
use App\Models\CommunityReport;
use App\Models\DataSource;
use App\Models\PublicCommitment;
use App\Models\PublicProject;
use App\Support\Accountability;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Government Accountability Centre (public). Only records that are published AND verified against an
 * official source are shown (EditorialState::live). Community reports are received here and never
 * published as submitted.
 */
class AccountabilityController
{
    public function hub(): View
    {
        $projects = PublicProject::query()->live();
        $category = Category::query()->where('slug', 'accountability')->first();

        return view('accountability.hub', [
            'counts' => [
                'projects' => (clone $projects)->count(),
                'stalled' => (clone $projects)->whereIn('project_status', ['stalled', 'abandoned'])->count(),
                'promises' => PublicCommitment::query()->live()->count(),
                'kept' => PublicCommitment::query()->live()->where('commitment_status', 'kept')->count(),
                'broken' => PublicCommitment::query()->live()->where('commitment_status', 'broken')->count(),
                'budgets' => BudgetLine::query()->live()->count(),
            ],
            'trackers' => collect(Accountability::TRACKERS)->map(fn ($label, $sector) => [
                'label' => $label, 'sector' => $sector, 'count' => PublicProject::query()->live()->where('sector', $sector)->count(),
            ]),
            'latestProjects' => PublicProject::query()->live()->latest('published_at')->limit(6)->get(),
            'latestPromises' => PublicCommitment::query()->live()->with('figure')->latest('published_at')->limit(6)->get(),
            'reports' => $category ? Article::query()->visible()->where('category_id', $category->id)->with(['author', 'category'])->latest('publish_at')->limit(6)->get() : collect(),
        ]);
    }

    public function projects(Request $request): View
    {
        $filters = $request->validate([
            'sector' => ['nullable', Rule::in(array_keys(Accountability::SECTORS))],
            'state' => ['nullable', Rule::in(array_keys(Accountability::STATES))],
            'status' => ['nullable', Rule::in(array_keys(Accountability::PROJECT_STATUSES))],
        ]);

        return view('accountability.projects', [
            'projects' => PublicProject::query()->live()->with(['latestUpdate', 'figure'])
                ->when($filters['sector'] ?? null, fn ($q, $v) => $q->where('sector', $v))
                ->when($filters['state'] ?? null, fn ($q, $v) => $q->where('state', $v))
                ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('project_status', $v))
                ->orderBy('title')->paginate(30)->withQueryString(),
            'filters' => $filters,
            'heading' => isset($filters['sector']) ? (Accountability::TRACKERS[$filters['sector']] ?? Accountability::SECTORS[$filters['sector']].' projects') : 'Public project tracker',
        ]);
    }

    public function project(string $slug): View
    {
        $project = PublicProject::query()->live()->where('slug', $slug)->with(['figure', 'sources', 'updates'])->firstOrFail();

        return view('accountability.project', ['project' => $project, 'coverage' => $project->coverage(6)]);
    }

    public function promises(Request $request): View
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(array_keys(Accountability::COMMITMENT_STATUSES))],
            'state' => ['nullable', Rule::in(array_keys(Accountability::STATES))],
        ]);
        $base = PublicCommitment::query()->live();

        return view('accountability.promises', [
            'promises' => (clone $base)->with('figure')
                ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('commitment_status', $v))
                ->when($filters['state'] ?? null, fn ($q, $v) => $q->where('state', $v))
                ->orderByDesc('made_on')->paginate(30)->withQueryString(),
            'tally' => (clone $base)->selectRaw('commitment_status, COUNT(*) AS total')->groupBy('commitment_status')->pluck('total', 'commitment_status'),
            'filters' => $filters,
        ]);
    }

    public function promise(string $slug): View
    {
        $promise = PublicCommitment::query()->live()->where('slug', $slug)->with(['figure', 'sources', 'updates'])->firstOrFail();

        return view('accountability.promise', ['promise' => $promise, 'coverage' => $promise->coverage(6)]);
    }

    public function budgets(Request $request): View
    {
        $filters = $request->validate([
            'year' => ['nullable', 'integer', 'min:1999', 'max:2100'],
            'state' => ['nullable', Rule::in(array_keys(Accountability::STATES))],
        ]);
        $lines = BudgetLine::query()->live()
            ->when($filters['year'] ?? null, fn ($q, $v) => $q->where('fiscal_year', $v))
            ->when($filters['state'] ?? null, fn ($q, $v) => $q->where('state', $v))
            ->with('sources')->orderByDesc('fiscal_year')->orderBy('state')->orderByDesc('approved_ngn')->limit(300)->get();

        return view('accountability.budgets', [
            'lines' => $lines,
            'bySector' => $lines->groupBy('sector')->map(fn ($group) => [
                'approved' => $group->sum('approved_ngn'), 'released' => $group->sum('released_ngn'), 'spent' => $group->sum('spent_ngn'), 'lines' => $group->count(),
            ])->sortByDesc('approved'),
            'years' => BudgetLine::query()->live()->distinct()->orderByDesc('fiscal_year')->pluck('fiscal_year'),
            'filters' => $filters,
        ]);
    }

    /** Evidence Centre: the official sources behind every published record. */
    public function evidence(): View
    {
        $types = [PublicProject::class, PublicCommitment::class, BudgetLine::class];
        // Only sources of live records are fetched (the limit applies to those, not to drafts).
        $sources = DataSource::query()->where(function ($query) use ($types) {
            foreach ($types as $model) {
                $query->orWhere(fn ($q) => $q->where('sourceable_type', (new $model)->getMorphClass())->whereIn('sourceable_id', $model::query()->live()->select('id')));
            }
        })->with('sourceable')->latest('retrieved_on')->limit(200)->get()
            ->filter(fn (DataSource $s) => ($s->sourceable instanceof PublicProject || $s->sourceable instanceof PublicCommitment || $s->sourceable instanceof BudgetLine)
                && $s->sourceable->isLive());

        // Whole rows: each type builds its own address (budget lines need their year and state).
        $official = collect($types)->flatMap(fn ($model) => $model::query()->live()->whereNotNull('official_url')->latest('published_at')->limit(200)->get()
            ->map(fn ($record) => ['record' => $record, 'url' => $record->official_url]));

        return view('accountability.evidence', ['sources' => $sources, 'official' => $official]);
    }

    public function reportForm(): View
    {
        return view('accountability.report', ['projects' => PublicProject::query()->live()->orderBy('title')->get(['id', 'title', 'state'])]);
    }

    public function storeReport(Request $request): RedirectResponse
    {
        // Honeypot field: people do not see it; automated form fillers do.
        if (filled($request->input('website'))) {
            return redirect()->route('accountability.report')->with('report', 'Thank you. Our reporters will check what you sent.');
        }

        $data = $request->validateWithBag('report', [
            'title' => ['required', 'string', 'max:200'],
            'state' => ['required', Rule::in(array_keys(Accountability::STATES))],
            'lga' => ['nullable', 'string', 'max:120'],
            'place' => ['nullable', 'string', 'max:200'],
            'project_id' => ['nullable', 'integer', Rule::exists('public_projects', 'id')->where('status', 'published')->whereNotNull('verified_at')],
            'description' => ['required', 'string', 'min:20', 'max:5000'],
            'reporter_name' => ['nullable', 'string', 'max:120'],
            'contact' => ['nullable', 'string', 'max:200'],
            'understood' => ['accepted'],
        ], [
            'title.required' => 'Say in a few words what you are reporting.',
            'description.required' => 'Describe what you saw: where, when, and what is wrong.',
            'description.min' => 'Please describe what you saw in a little more detail.',
            'understood.accepted' => 'Please confirm you have read how we use your report.',
        ]);

        $report = CommunityReport::create([
            'reference' => self::reference(),
            'project_id' => $data['project_id'] ?? null,
            'title' => $data['title'],
            'state' => $data['state'],
            'lga' => $data['lga'] ?? null,
            'place' => $data['place'] ?? null,
            'description' => $data['description'],
            'reporter_name' => $data['reporter_name'] ?? null,
            'contact' => filled($data['contact'] ?? null) ? $data['contact'] : null,
            'status' => 'new',
            'fingerprint' => hash_hmac('sha256', $request->ip().'|'.now()->toDateString(), (string) config('app.key')),
        ]);

        app(\App\Services\NewsroomNotifier::class)->toAbility('community.reports', 'community_report',
            'New community report '.$report->reference.' ('.$report->state.')', route('admin.community-reports.show', $report));

        return redirect()->route('accountability.report')->with('report', 'Thank you. Your report '.$report->reference.' has reached our newsroom. Reporters check every report before anything is published.');
    }

    private static function reference(): string
    {
        do {
            $reference = 'CR-'.Str::upper(Str::random(6));
        } while (DB::table('community_reports')->where('reference', $reference)->exists());

        return $reference;
    }
}
