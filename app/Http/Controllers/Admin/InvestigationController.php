<?php

namespace App\Http\Controllers\Admin;

use App\Enums\Role;
use App\Models\Article;
use App\Models\Investigation;
use App\Models\InvestigationEvidence;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Investigations\EvidenceVault;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Illuminate\View\View;

/**
 * Investigation centre (Master plan module 06). Need to know: an investigation, its evidence and its log are
 * visible only to its team and the platform owner. Everything is audited.
 */
class InvestigationController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        abort_unless($user->role->isNewsroom(), 403);
        $this->audit->record('investigation.list_viewed', null, [], $user);

        return view('admin.investigations.index', [
            'investigations' => Investigation::query()->with('lead')->withCount(['evidence', 'members'])
                ->when($user->role !== Role::Owner, fn ($q) => $q->whereHas('members', fn ($m) => $m->whereKey($user->id)))
                ->orderByRaw("status = 'closed'")->latest('updated_at')->get(),
            'canCreate' => $user->canAccess('investigations.create'),
            'staff' => $this->staff(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('investigations.create');
        $data = $request->validate([
            'codename' => ['required', 'string', 'max:120'],
            'summary' => ['nullable', 'string', 'max:5000'],
            'members' => ['nullable', 'array'],
            'members.*' => ['integer', $this->staffRule()],
        ], ['codename.required' => 'Give the investigation a codename (it shows in lists; keep the real subject out of it if sensitive).']);

        $user = $request->user();
        $investigation = DB::transaction(function () use ($data, $user) {
            $investigation = Investigation::create(['codename' => $data['codename'], 'summary' => $data['summary'] ?? null, 'status' => 'open',
                'lead_id' => $user->id, 'created_by' => $user->id]);
            $ids = array_unique(array_merge([$user->id], array_map('intval', $data['members'] ?? [])));
            $investigation->members()->sync(collect($ids)->mapWithKeys(fn ($id) => [$id => ['added_at' => now()]])->all());

            return $investigation;
        });
        $this->audit->record('investigation.created', $investigation, ['members' => $investigation->members()->count()], $user);

        return redirect()->route('admin.investigations.show', $investigation)->with('message', 'Investigation opened. Only its team can see it.');
    }

    public function show(Request $request, Investigation $investigation): View
    {
        $this->authorizeView($request, $investigation);
        $this->audit->record('investigation.viewed', $investigation, [], $request->user());

        return view('admin.investigations.show', [
            'investigation' => $investigation->load(['lead', 'article', 'members', 'evidence.adder', 'notes.author']),
            'canManage' => $investigation->managedBy($request->user()),
            'staff' => $this->staff(),
            'articles' => $this->linkableArticles($request)->latest('updated_at')->limit(60)->get(['id', 'title']),
        ]);
    }

    public function update(Request $request, Investigation $investigation): RedirectResponse
    {
        $this->authorizeView($request, $investigation);
        abort_unless($investigation->managedBy($request->user()), 403);
        $data = $request->validate([
            'codename' => ['required', 'string', 'max:120'],
            'summary' => ['nullable', 'string', 'max:5000'],
            'status' => ['required', Rule::in(array_keys(Investigation::STATUSES))],
            'lead_id' => ['required', 'integer', $this->staffRule()],
            'article_id' => ['nullable', 'integer', function (string $attribute, mixed $value, \Closure $fail) use ($request, $investigation) {
                // Keeping the story already linked is always allowed; a new link must be one the editor may see.
                if ((int) $value !== (int) $investigation->article_id && ! $this->linkableArticles($request)->whereKey((int) $value)->exists()) {
                    $fail('Choose a story you have access to.');
                }
            }],
            'members' => ['nullable', 'array'],
            'members.*' => ['integer', $this->staffRule()],
        ]);
        $before = $investigation->members()->pluck('users.id')->map(fn ($id) => (int) $id)->all();
        $members = array_values(array_unique(array_merge([(int) $data['lead_id']], array_map('intval', $data['members'] ?? []))));
        $leadBefore = $investigation->lead_id;
        $articleBefore = $investigation->article_id;

        DB::transaction(function () use ($investigation, $data, $members, $before) {
            $investigation->fill(['codename' => $data['codename'], 'summary' => $data['summary'] ?? null, 'status' => $data['status'],
                'lead_id' => (int) $data['lead_id'], 'article_id' => $data['article_id'] ?? null]);
            $investigation->closed_at = $data['status'] === 'closed' ? ($investigation->closed_at ?? now()) : null;
            $investigation->save();
            $investigation->members()->sync(collect($members)->mapWithKeys(fn ($id) => [$id => in_array($id, $before, true) ? [] : ['added_at' => now()]])->all());
        });
        $this->audit->record('investigation.updated', $investigation, [
            'status' => $investigation->status,
            'lead' => (int) $leadBefore !== (int) $investigation->lead_id ? $leadBefore.'->'.$investigation->lead_id : null,
            'article' => (int) $articleBefore !== (int) $investigation->article_id ? ($articleBefore ?? 'none').'->'.($investigation->article_id ?? 'none') : null,
            'added' => implode(',', array_diff($members, $before)),
            'removed' => implode(',', array_diff($before, $members)),
        ], $request->user());

        return back()->with('message', 'Investigation saved.');
    }

    public function storeEvidence(Request $request, Investigation $investigation, EvidenceVault $vault): RedirectResponse
    {
        $this->authorizeView($request, $investigation);
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(InvestigationEvidence::KINDS))],
            'title' => ['required', 'string', 'max:250'],
            'description' => ['nullable', 'string', 'max:10000'],
            'source_ref' => ['nullable', 'string', 'max:2000'],
            'reference_url' => ['nullable', 'url:https,http', 'max:2048'],
            'file' => ['nullable', 'file', 'max:'.(int) (EvidenceVault::MAX_BYTES / 1024)],
        ], ['file.max' => 'The file must be smaller than 15 MB.', 'title.required' => 'Say what this evidence is.']);

        $evidence = new InvestigationEvidence(Arr::except($data, ['file']) + ['investigation_id' => $investigation->id, 'added_by' => $request->user()->id]);
        if ($request->hasFile('file')) {
            $vault->store($request->file('file'), $evidence);
        }
        try {
            $evidence->save();
        } catch (\Throwable $e) {
            $vault->discard($evidence);
            throw $e;
        }
        $investigation->touch();
        $this->audit->record('investigation.evidence_added', $investigation, ['evidence' => $evidence->id, 'file' => $evidence->file_path !== null, 'source' => filled($data['source_ref'] ?? null)], $request->user());

        return back()->with('message', 'Evidence added'.($evidence->file_path ? ' (file stored encrypted)' : '').'.');
    }

    public function download(Request $request, Investigation $investigation, InvestigationEvidence $evidence, EvidenceVault $vault): Response
    {
        $this->authorizeView($request, $investigation);
        abort_unless((int) $evidence->investigation_id === (int) $investigation->id, 404);
        $contents = $vault->read($evidence);
        $name = str_replace(['/', '\\', '"', "\r", "\n"], '', (string) $evidence->file_name) ?: 'evidence';
        $this->audit->record('investigation.evidence_downloaded', $investigation, ['evidence' => $evidence->id], $request->user());

        return response($contents, 200, [
            'Content-Type' => (string) $evidence->mime,
            'Content-Disposition' => HeaderUtils::makeDisposition('attachment', $name, str_replace('%', '', Str::ascii($name)) ?: 'evidence'),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Show a confidential source reference on a deliberate request (a form post, not a link); the reveal is audited. */
    public function reveal(Request $request, Investigation $investigation, InvestigationEvidence $evidence): View
    {
        $this->authorizeView($request, $investigation);
        abort_unless((int) $evidence->investigation_id === (int) $investigation->id && filled($evidence->source_ref), 404);
        $this->audit->record('investigation.source_revealed', $investigation, ['evidence' => $evidence->id], $request->user());

        return view('admin.investigations.reveal', ['investigation' => $investigation, 'evidence' => $evidence]);
    }

    public function storeNote(Request $request, Investigation $investigation): RedirectResponse
    {
        $this->authorizeView($request, $investigation);
        $body = $request->validate(['body' => ['required', 'string', 'max:10000']], ['body.required' => 'Write the note.'])['body'];
        $investigation->notes()->create(['user_id' => $request->user()->id, 'body' => $body]);
        $investigation->touch();
        $this->audit->record('investigation.note_added', $investigation, [], $request->user());

        return back()->with('message', 'Note added to the log.');
    }

    private function authorizeView(Request $request, Investigation $investigation): void
    {
        if (! $investigation->visibleTo($request->user())) {
            // Not even a hint that it exists.
            abort(404);
        }
    }

    /** Stories this user may see (ArticlePolicy::view): the whole library, or only their own. */
    private function linkableArticles(Request $request): Builder
    {
        $user = $request->user();

        return Article::query()->when(! $user->canAccess('articles.library'), fn ($q) => $q->where('user_id', $user->id));
    }

    private function staffRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) {
            if (! $this->isStaff((int) $value)) {
                $fail('Only active newsroom members can be on an investigation.');
            }
        };
    }

    private function staff()
    {
        return User::query()->where('is_active', true)->orderBy('name')->get()->filter(fn (User $u) => $u->role->isNewsroom())->values();
    }

    private function isStaff(int $id): bool
    {
        $user = User::query()->find($id);

        return $user !== null && $user->is_active && $user->role->isNewsroom();
    }
}
