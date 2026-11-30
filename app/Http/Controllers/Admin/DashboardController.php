<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ArticleStatus;
use App\Models\Article;
use App\Models\Comment;
use App\Models\Media;
use App\Services\Editorial\ArticleWorkflow;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class DashboardController
{
    public function index(Request $request, ArticleWorkflow $workflow): View
    {
        $user = $request->user();
        $library = $user->canAccess('articles.library');
        $scope = fn () => Article::query()->with(['category', 'author'])->when(! $library, fn ($q) => $q->where('user_id', $user->id));

        $inReview = $scope()->where('status', ArticleStatus::Review->value)->latest('updated_at')->limit(10)->get();
        $readyToPublish = $user->canAccess('articles.publish')
            ? $inReview->filter(fn (Article $a) => $workflow->validApprovalFor($a, $a->currentContentHash()) !== null)
            : collect();

        return view('admin.dashboard', [
            'counts' => [
                'All articles' => $scope()->count(),
                'Public' => $scope()->visible()->count(),
                'Drafts' => $scope()->where('status', ArticleStatus::Draft->value)->count(),
                'In review' => $scope()->where('status', ArticleStatus::Review->value)->count(),
                'Scheduled' => $scope()->where('status', ArticleStatus::Scheduled->value)->where('publish_at', '>', now())->count(),
            ],
            'inReview' => $inReview,
            'readyToPublish' => $readyToPublish,
            'recent' => $scope()->latest('updated_at')->limit(8)->get(),
            'mediaPending' => $user->canAccess('media.approve') ? Media::query()->where('status', Media::STAGING)->count() : null,
            'commentsPending' => $user->canAccess('audience.manage') ? Comment::query()->where('status', 'pending')->count() : null,
            'requests30' => $user->canAccess('analytics.view') ? (int) DB::table('article_views')->where('day', '>=', now()->subDays(29)->toDateString())->sum('views') : null,
        ]);
    }
}
