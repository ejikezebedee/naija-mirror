<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ArticleStatus;
use App\Models\Article;
use App\Models\Assignment;
use App\Models\BreakingAlert;
use App\Models\BudgetLine;
use App\Models\Comment;
use App\Models\CommunityReport;
use App\Models\NewsletterSubscriber;
use App\Models\PublicCommitment;
use App\Models\PublicProject;
use App\Services\Analytics\Report;
use App\Services\Shop\ShopFigures;
use App\Support\Tables;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * Executive dashboard (Master plan module 01): the organisation on one page. Every figure is counted
 * from the site's own records; anything not yet measured (revenue) says so instead of showing a number.
 */
class ExecutiveController
{
    public function index(Request $request): View
    {
        Gate::authorize('executive.view');
        $days = (int) ($request->validate(['days' => ['nullable', 'in:7,28,90']])['days'] ?? 28);
        $to = now('UTC')->startOfDay();
        $from = $to->copy()->subDays($days - 1);
        $previousFrom = $from->copy()->subDays($days);

        $report = new Report($from, $to);
        $published = fn (Carbon $start, Carbon $end) => Article::query()->whereNotNull('first_published_at')
            ->whereBetween('first_published_at', [$start, $end->copy()->endOfDay()]);

        return view('admin.executive', [
            'days' => $days,
            'from' => $from,
            'to' => $to,
            'audience' => ['now' => $report->totals(), 'before' => $report->previousTotals(), 'daily' => $report->daily()],
            'shopSales' => Gate::allows('shop.money') && Gate::allows('shop.orders') && Tables::ready('shop_orders') ? app(ShopFigures::class)->sales($from, $to) : null,
            'topStories' => $report->stories(5),
            'topSections' => $report->groups('section', 5),
            'sources' => $report->dimension('source', 5),
            'publishing' => [
                'now' => $published($from, $to)->count(),
                'before' => $published($previousFrom, $from->copy()->subDay())->count(),
                'bySection' => $published($from, $to)->join('categories', 'categories.id', '=', 'articles.category_id')
                    ->selectRaw('categories.name AS name, COUNT(*) AS total')->groupBy('categories.name')->orderByDesc('total')->limit(8)->pluck('total', 'name'),
                'byWriter' => $published($from, $to)->join('users', 'users.id', '=', 'articles.user_id')
                    ->selectRaw('users.name AS name, COUNT(*) AS total')->groupBy('users.name')->orderByDesc('total')->limit(8)->pluck('total', 'name'),
                'podcasts' => $published($from, $to)->where('kind', 'podcast')->count(),
            ],
            'workload' => [
                'review' => Article::query()->where('status', ArticleStatus::Review->value)->count(),
                'drafts' => Article::query()->where('status', ArticleStatus::Draft->value)->count(),
                'scheduled' => Article::query()->where('status', ArticleStatus::Scheduled->value)->where('publish_at', '>', now())->count(),
                'openAssignments' => Assignment::query()->active()->count(),
                'overdueAssignments' => Assignment::query()->active()->whereNotNull('due_at')->where('due_at', '<', now())->count(),
                'doneAssignments' => Assignment::query()->where('status', 'done')->where('completed_at', '>=', $from)->count(),
                'breaking' => BreakingAlert::query()->active()->count(),
            ],
            'accountability' => [
                'live' => PublicProject::query()->live()->count() + PublicCommitment::query()->live()->count() + BudgetLine::query()->live()->count(),
                'awaiting' => PublicProject::query()->whereNull('verified_at')->count() + PublicCommitment::query()->whereNull('verified_at')->count() + BudgetLine::query()->whereNull('verified_at')->count(),
                'reportsNew' => CommunityReport::query()->where('status', 'new')->count(),
                'reportsPeriod' => CommunityReport::query()->where('created_at', '>=', $from)->count(),
            ],
            'audienceBase' => [
                'subscribers' => NewsletterSubscriber::query()->where('status', 'confirmed')->count(),
                'newSubscribers' => NewsletterSubscriber::query()->where('status', 'confirmed')->where('confirmed_at', '>=', $from)->count(),
                'commentsPending' => Comment::query()->where('status', 'pending')->count(),
                'enquiriesNew' => DB::table('enquiries')->where('status', 'new')->count(),
            ],
        ]);
    }
}
