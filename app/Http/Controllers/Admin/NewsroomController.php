<?php

namespace App\Http\Controllers\Admin;

use App\Mail\AssignmentNotice;
use App\Models\Article;
use App\Models\Assignment;
use App\Models\Category;
use App\Models\Desk;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\NewsroomNotifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

/**
 * Newsroom management (Master plan module 03): desks and assignments.
 * Editors manage everything; section editors manage the assignments of their own desks; everyone sees and
 * updates the work given to them.
 */
class NewsroomController
{
    public function __construct(private readonly AuditLogger $audit) {}

    // ---------------------------------------------------------------- assignments

    public function assignments(Request $request): View
    {
        $user = $request->user();
        Gate::authorize('newsroom.access');
        $filters = $request->validate([
            'show' => ['nullable', 'in:mine,all,overdue,done'],
            'desk' => ['nullable', 'integer'],
            'open' => ['nullable', 'integer'],
        ]);
        $show = $filters['show'] ?? 'mine';

        $query = Assignment::query()->with(['desk', 'assignee', 'assigner', 'article'])
            ->where(fn ($q) => $this->visibleTo($q, $user));
        match ($show) {
            'mine' => $query->where('assignee_id', $user->id)->active(),
            'overdue' => $query->active()->whereNotNull('due_at')->where('due_at', '<', now()),
            'done' => $query->whereIn('status', ['done', 'cancelled']),
            default => $query->active(),
        };
        if (! empty($filters['desk'])) {
            $query->where('desk_id', (int) $filters['desk']);
        }

        return view('admin.newsroom.assignments', [
            'assignments' => $query->orderByRaw('due_at IS NULL')->orderBy('due_at')->orderByDesc('id')->paginate(40)->withQueryString(),
            'show' => $show,
            'deskFilter' => $filters['desk'] ?? null,
            'openId' => $filters['open'] ?? null,
            'desks' => Desk::query()->orderBy('name')->get(),
            'managedDesks' => $this->managedDesks($user),
            'staff' => User::query()->where('is_active', true)->orderBy('name')->get()->filter(fn (User $u) => $u->role->isNewsroom())->values(),
            'canCreate' => $this->managedDesks($user)->isNotEmpty() || $user->canAccess('newsroom.manage'),
            'counts' => [
                'mine' => Assignment::query()->active()->where('assignee_id', $user->id)->count(),
                'overdue' => Assignment::query()->where(fn ($q) => $this->visibleTo($q, $user))->active()->whereNotNull('due_at')->where('due_at', '<', now())->count(),
            ],
        ]);
    }

    public function storeAssignment(Request $request): RedirectResponse
    {
        $user = $request->user();
        $data = $this->validateAssignment($request);
        $desk = isset($data['desk_id']) ? Desk::query()->find($data['desk_id']) : null;
        abort_unless($this->mayManage($user, $desk), 403);

        $assignment = Assignment::create($data + ['assigned_by' => $user->id, 'status' => 'open']);
        $this->audit->record('assignment.created', $assignment, ['assignee' => $assignment->assignee_id, 'type' => $assignment->type], $user);
        $this->notifyAssignee($assignment, $user);

        return redirect()->route('admin.assignments', ['show' => 'all'])->with('message', 'Assignment created'.($assignment->assignee ? ' and sent to '.$assignment->assignee->name : '').'.');
    }

    public function updateAssignment(Request $request, Assignment $assignment): RedirectResponse
    {
        $user = $request->user();
        abort_unless($this->mayManage($user, $assignment->desk), 403);
        $data = $this->validateAssignment($request);
        $newDesk = isset($data['desk_id']) ? Desk::query()->find($data['desk_id']) : null;
        abort_unless($this->mayManage($user, $newDesk), 403);

        $previousAssignee = $assignment->assignee_id;
        $assignment->update($data);
        $this->audit->record('assignment.updated', $assignment, ['assignee' => $assignment->assignee_id], $user);
        if ((int) $assignment->assignee_id !== (int) $previousAssignee) {
            $this->notifyAssignee($assignment, $user);
        }

        return back()->with('message', 'Assignment updated.');
    }

    /** The assignee (or a manager) moves the work along: in progress, filed, done; managers may also cancel. */
    public function status(Request $request, Assignment $assignment): RedirectResponse
    {
        $user = $request->user();
        $manages = $this->mayManage($user, $assignment->desk);
        abort_unless($manages || (int) $assignment->assignee_id === (int) $user->id, 403);

        $data = $request->validate([
            'status' => ['required', Rule::in(array_keys(Assignment::STATUSES))],
            'outcome' => ['nullable', 'string', 'max:2000'],
            'article_id' => ['nullable', 'integer', 'exists:articles,id'],
        ], ['status.in' => 'Choose a status from the list.']);

        if (in_array($data['status'], ['cancelled', 'open'], true) && ! $manages) {
            throw ValidationException::withMessages(['status' => 'Only an editor can cancel or reopen an assignment.']);
        }
        // A closed assignment (and a signed-off review outcome) can only be reopened by an editor.
        if (in_array($assignment->status, ['done', 'cancelled'], true) && ! $manages) {
            throw ValidationException::withMessages(['status' => 'This assignment is closed. Ask an editor to reopen it.']);
        }
        if ($data['status'] === 'done') {
            if ($assignment->type === 'legal_review' && ! $user->canAccess('legal.review')) {
                throw ValidationException::withMessages(['status' => 'A legal review can only be signed off by a legal reviewer.']);
            }
            if ($assignment->type === 'fact_check' && ! $user->canAccess('articles.fact-check')) {
                throw ValidationException::withMessages(['status' => 'A fact check can only be completed by a fact-checker or an editor.']);
            }
            if (in_array($assignment->type, ['legal_review', 'fact_check'], true) && blank($data['outcome'] ?? null)) {
                throw ValidationException::withMessages(['outcome' => 'Write the outcome of the review (what was checked and the conclusion).']);
            }
        }
        if (isset($data['article_id']) && $data['article_id'] && ! $user->can('view', Article::query()->findOrFail($data['article_id']))) {
            throw ValidationException::withMessages(['article_id' => 'You cannot link that article.']);
        }

        $assignment->fill([
            'status' => $data['status'],
            'outcome' => $data['outcome'] ?? $assignment->outcome,
            'article_id' => $data['article_id'] ?? $assignment->article_id,
            'completed_at' => in_array($data['status'], ['done', 'cancelled'], true) ? now() : null,
        ])->save();
        $this->audit->record('assignment.status', $assignment, ['status' => $assignment->status], $user);

        return back()->with('message', 'Assignment marked "'.Assignment::STATUSES[$assignment->status].'".');
    }

    // ---------------------------------------------------------------- desks

    public function desks(Request $request): View
    {
        abort_unless($request->user()->canAccessAnywhere('newsroom.manage'), 403);

        return view('admin.newsroom.desks', [
            'desks' => Desk::query()->with(['categories', 'members'])->withCount(['assignments as open_assignments' => fn ($q) => $q->active()])->orderBy('name')->get(),
            'categories' => Category::query()->with('parent')->orderBy('position')->get(),
            'staff' => User::query()->where('is_active', true)->orderBy('name')->get()->filter(fn (User $u) => $u->role->isNewsroom())->values(),
            'canEdit' => $request->user()->canAccess('newsroom.manage'),
        ]);
    }

    public function storeDesk(Request $request): RedirectResponse
    {
        Gate::authorize('newsroom.manage');
        $data = $this->validateDesk($request);
        $desk = DB::transaction(function () use ($data) {
            $desk = Desk::create(['name' => $data['name'], 'slug' => $this->deskSlug($data['name']), 'description' => $data['description'] ?? null]);
            $this->syncDesk($desk, $data);

            return $desk;
        });
        $this->audit->record('desk.created', $desk, [], $request->user());

        return back()->with('message', 'Desk "'.$desk->name.'" created.');
    }

    public function updateDesk(Request $request, Desk $desk): RedirectResponse
    {
        Gate::authorize('newsroom.manage');
        $data = $this->validateDesk($request);
        DB::transaction(function () use ($desk, $data) {
            $desk->update(['name' => $data['name'], 'description' => $data['description'] ?? null]);
            $this->syncDesk($desk, $data);
        });
        $this->audit->record('desk.updated', $desk, ['members' => count($data['members'] ?? []), 'sections' => count($data['categories'] ?? [])], $request->user());

        return back()->with('message', 'Desk "'.$desk->name.'" saved.');
    }

    public function destroyDesk(Request $request, Desk $desk): RedirectResponse
    {
        Gate::authorize('newsroom.manage');
        $name = $desk->name;
        $this->audit->record('desk.deleted', $desk, ['name' => $name], $request->user());
        $desk->delete();

        return back()->with('message', 'Desk "'.$name.'" removed. Its assignments stay, without a desk.');
    }

    // ---------------------------------------------------------------- helpers

    /** Desks whose assignments this person may manage. */
    private function managedDesks(User $user): Collection
    {
        if ($user->canAccess('newsroom.manage')) {
            return Desk::query()->orderBy('name')->get();
        }

        return $user->role->canOnDesk('newsroom.manage') ? $user->desks()->orderBy('name')->get() : collect();
    }

    private function mayManage(User $user, ?Desk $desk): bool
    {
        if ($user->canAccess('newsroom.manage')) {
            return true;
        }

        return $desk !== null && $user->is_active && $user->role->canOnDesk('newsroom.manage')
            && $user->desks()->whereKey($desk->id)->exists();
    }

    private function visibleTo(Builder $query, User $user): void
    {
        if ($user->canAccess('newsroom.manage')) {
            return;
        }
        $query->where('assignee_id', $user->id)->orWhere('assigned_by', $user->id);
        if ($user->role->canOnDesk('newsroom.manage')) {
            $query->orWhereIn('desk_id', $user->desks()->pluck('desks.id'));
        }
    }

    private function validateAssignment(Request $request): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'brief' => ['nullable', 'string', 'max:5000'],
            'type' => ['required', Rule::in(array_keys(Assignment::TYPES))],
            'priority' => ['required', Rule::in(array_keys(Assignment::PRIORITIES))],
            'desk_id' => ['nullable', 'integer', 'exists:desks,id'],
            'assignee_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
            'due_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
        ], [
            'title.required' => 'Say what the assignment is (a short title).',
            'due_at.date_format' => 'Enter the deadline as a date and time.',
        ]);
        if (! empty($data['assignee_id']) && ! User::query()->findOrFail($data['assignee_id'])->role->isNewsroom()) {
            throw ValidationException::withMessages(['assignee_id' => 'Choose a member of staff.']);
        }
        $data['due_at'] = filled($data['due_at'] ?? null) ? Carbon::createFromFormat('Y-m-d\TH:i', $data['due_at'], 'UTC') : null;
        $data['desk_id'] = $data['desk_id'] ?? null;
        $data['assignee_id'] = $data['assignee_id'] ?? null;

        return $data;
    }

    private function validateDesk(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:300'],
            'categories' => ['nullable', 'array'],
            'categories.*' => ['integer', 'exists:categories,id'],
            'members' => ['nullable', 'array'],
            'members.*' => ['integer', 'exists:users,id'],
            'leads' => ['nullable', 'array'],
            'leads.*' => ['integer'],
        ], ['name.required' => 'Give the desk a name, for example "Politics desk".']);
    }

    private function syncDesk(Desk $desk, array $data): void
    {
        $desk->categories()->sync($data['categories'] ?? []);
        $leads = array_map('intval', $data['leads'] ?? []);
        $members = [];
        foreach (array_map('intval', $data['members'] ?? []) as $id) {
            $members[$id] = ['is_lead' => in_array($id, $leads, true)];
        }
        $desk->members()->sync($members);
    }

    private function deskSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'desk';
        $slug = $base;
        for ($i = 2; Desk::query()->where('slug', $slug)->exists(); $i++) {
            $slug = $base.'-'.$i;
        }

        return $slug;
    }

    private function notifyAssignee(Assignment $assignment, User $by): void
    {
        $assignee = $assignment->assignee()->first();
        if ($assignee === null || (int) $assignee->id === (int) $by->id) {
            return;
        }
        if (blank($assignee->email)) {
            app(NewsroomNotifier::class)->assignment($assignee, $assignment->title, route('admin.assignments', ['open' => $assignment->id]));

            return;
        }
        try {
            Mail::to($assignee->email)->queue(new AssignmentNotice($assignment));
        } catch (Throwable $e) {
            report($e);
        }
        app(NewsroomNotifier::class)->assignment($assignee, $assignment->title, route('admin.assignments', ['open' => $assignment->id]).'#assignment-'.$assignment->id);
    }
}
