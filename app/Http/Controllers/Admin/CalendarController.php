<?php

namespace App\Http\Controllers\Admin;

use App\Models\Article;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/** Month view of planned, scheduled and published work (UTC), with embargoes highlighted. */
class CalendarController
{
    public function index(Request $request): View
    {
        abort_unless($request->user()->canAccess('articles.library'), 403);
        $data = $request->validate(['month' => ['nullable', 'date_format:Y-m']]);

        $month = isset($data['month']) ? Carbon::createFromFormat('!Y-m', $data['month'], 'UTC') : now('UTC')->startOfMonth();
        $start = $month->copy()->startOfMonth()->startOfWeek(Carbon::MONDAY);
        $end = $month->copy()->endOfMonth()->endOfWeek(Carbon::SUNDAY);

        $articles = Article::query()->with('category')
            ->where(fn ($q) => $q->whereBetween('publish_at', [$start, $end])->orWhereBetween('embargo_until', [$start, $end]))
            ->orderBy('publish_at')
            ->get();

        $byDay = [];
        foreach ($articles as $article) {
            $day = ($article->publish_at ?? $article->embargo_until)->toDateString();
            $byDay[$day][] = $article;
        }

        $weeks = [];
        for ($cursor = $start->copy(); $cursor->lte($end); $cursor->addDay()) {
            $weeks[$cursor->format('o-W')][] = $cursor->copy();
        }

        return view('admin.calendar', [
            'month' => $month,
            'weeks' => $weeks,
            'byDay' => $byDay,
            'previous' => $month->copy()->subMonth()->format('Y-m'),
            'next' => $month->copy()->addMonth()->format('Y-m'),
        ]);
    }
}
