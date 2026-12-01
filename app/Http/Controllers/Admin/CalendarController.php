<?php

namespace App\Http\Controllers\Admin;

use App\Models\Article;
use App\Models\Assignment;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/** Month view of planned, scheduled and published work (UTC), with embargoes and assignment deadlines. */
class CalendarController
{
    public function index(Request $request): View
    {
        // Everyone in the newsroom sees their deadlines; only those with the library see everyone's stories.
        abort_unless($request->user()->canAccess('newsroom.access'), 403);
        $library = $request->user()->canAccess('articles.library');
        $data = $request->validate(['month' => ['nullable', 'date_format:Y-m']]);

        $month = isset($data['month']) ? Carbon::createFromFormat('!Y-m', $data['month'], 'UTC') : now('UTC')->startOfMonth();
        $start = $month->copy()->startOfMonth()->startOfWeek(Carbon::MONDAY);
        $end = $month->copy()->endOfMonth()->endOfWeek(Carbon::SUNDAY);

        $articles = Article::query()->with('category')->when(! $library, fn ($q) => $q->where('user_id', $request->user()->id))
            ->where(fn ($q) => $q->whereBetween('publish_at', [$start, $end])->orWhereBetween('embargo_until', [$start, $end]))
            ->orderBy('publish_at')
            ->get();

        $byDay = [];
        foreach ($articles as $article) {
            $day = ($article->publish_at ?? $article->embargo_until)->toDateString();
            $byDay[$day][] = $article;
        }

        // Assignment deadlines in the same month (only those this person may see).
        $user = $request->user();
        $deadlines = Assignment::query()->with('assignee')->active()->whereBetween('due_at', [$start, $end])
            ->when(! $user->canAccess('newsroom.manage'), fn ($q) => $q->where(fn ($w) => $w->where('assignee_id', $user->id)->orWhere('assigned_by', $user->id)
                ->when($user->role->canOnDesk('newsroom.manage'), fn ($d) => $d->orWhereIn('desk_id', $user->desks()->pluck('desks.id')))))
            ->orderBy('due_at')->get();
        $deadlinesByDay = [];
        foreach ($deadlines as $assignment) {
            $deadlinesByDay[$assignment->due_at->toDateString()][] = $assignment;
        }

        $weeks = [];
        for ($cursor = $start->copy(); $cursor->lte($end); $cursor->addDay()) {
            $weeks[$cursor->format('o-W')][] = $cursor->copy();
        }

        return view('admin.calendar', [
            'month' => $month,
            'weeks' => $weeks,
            'byDay' => $byDay,
            'deadlinesByDay' => $deadlinesByDay,
            'previous' => $month->copy()->subMonth()->format('Y-m'),
            'next' => $month->copy()->addMonth()->format('Y-m'),
        ]);
    }
}
