<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ArticleStatus;
use App\Models\Article;
use App\Models\NewsroomPackage;
use App\Models\NewsroomToken;
use App\Services\AuditLogger;
use App\Services\Editorial\ArticleWorkflow;
use App\Services\Newsroom\NewsroomAccount;
use App\Services\NewsEngine\NewsEngine;
use App\Services\Newsroom\NewsroomDesk;
use App\Services\Newsroom\NewsroomMonitor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The owner's screen for the automated newsroom (ported and adapted from the AI desk screen on feature/ai-desk): the
 * switch, limits, pause and resume, today's count, recent packages with their gate reports, the API tokens (never
 * their secrets) and unpublishing AI stories; and the Movements desk switch and its daily cap (owner decisions of
 * 2026-12-12). Permission newsroom.ai_manage (owner, administrator).
 */
class NewsroomDeskController
{
    public function __construct(
        private readonly NewsroomDesk $desk,
        private readonly NewsroomAccount $account,
        private readonly AuditLogger $audit,
        private readonly ArticleWorkflow $workflow,
    ) {}

    public function index(): View
    {
        Gate::authorize('newsroom.ai_manage');
        if (request()->query('monitor') === '1') {
            return view('admin.newsroom-desk.monitor', NewsroomMonitor::snapshot($this->desk));
        }
        $system = $this->account->find();

        return view('admin.newsroom-desk.index', [
            'enabled' => $this->desk->enabled(),
            // One line for the automated newsroom; with two engines one line for each, with its name.
            'desks' => $desks = $this->desk->all(),
            'each' => fn (callable $say) => new HtmlString(implode('<br>', array_map(fn (NewsroomDesk $d) => e((count($desks) > 1 ? ucfirst($d->name()).': ' : '').$say($d)), $desks))),
            'dailyLimit' => $this->desk->dailyLimit(),
            'gapSeconds' => $this->desk->gapSeconds(),
            'movementsDesk' => $this->desk->movementsDesk(),
            'movementDailyLimit' => $this->desk->movementDailyLimit(),
            'movementsToday' => $this->desk->movementsPublishedToday(),
            'movementReview' => (bool) config('newsroom_api.sections.movement_human_review', false),
            'system' => $system,
            'independentApproval' => (bool) config('newsroom.independent_approval'),
            'packages' => NewsroomPackage::query()->with('token:id,name')->latest('id')->limit(50)->get(),
            'tokens' => NewsroomToken::query()->orderBy('id')->get(),
            'stories' => $system === null ? collect() : Article::query()->where('user_id', $system->id)->where('ai_generated', true)
                ->where('created_at', '>=', now()->subDays(14))->latest('id')->limit(100)->get(),
        ]);
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        Gate::authorize('newsroom.ai_manage');
        // A server-configured limit may exceed the range an editor can set here.
        // An empty field preserves it without granting permission to set a new high limit.
        $keepServerLimit = $this->desk->dailyLimit() > 200;
        $data = $request->validate([
            'enabled' => ['nullable', 'boolean'],
            'daily_limit' => [$keepServerLimit ? 'nullable' : 'required', 'integer', 'min:1', 'max:200'],
            'gap_seconds' => ['required', 'integer', 'min:0', 'max:86400'],
            // Movements desk (owner decisions of 2026-12-12). Absent fields keep their current value (the form always sends them).
            'movements_desk' => ['nullable', 'boolean'],
            'movement_daily_limit' => ['nullable', 'integer', 'min:0', 'max:200'],
        ]);
        $new = ['enabled' => $request->boolean('enabled'), 'gap_seconds' => (int) $data['gap_seconds'],
            'movements_desk' => $request->has('movements_desk') ? $request->boolean('movements_desk') : $this->desk->movementsDesk(),
            'movement_daily_limit' => isset($data['movement_daily_limit']) ? (int) $data['movement_daily_limit'] : $this->desk->movementDailyLimit()];
        if (isset($data['daily_limit'])) {
            $new['daily_limit'] = (int) $data['daily_limit'];
        }
        $current = ['enabled' => $this->desk->enabled(), 'daily_limit' => $this->desk->dailyLimit(), 'gap_seconds' => $this->desk->gapSeconds(),
            'movements_desk' => $this->desk->movementsDesk(), 'movement_daily_limit' => $this->desk->movementDailyLimit()];
        $changed = [];
        foreach ($new as $name => $value) {
            if ($value !== $current[$name]) {
                $this->desk->put($name, $value, $request->user()->id);
                $changed[] = $name.'='.var_export($value, true);
            }
        }
        if ($changed !== []) {
            $this->audit->record('newsroom.settings_updated', 'Automated newsroom', ['changes' => implode(', ', $changed)]);
        }

        return back()->with('message', $changed === [] ? 'No changes.' : 'Automated newsroom settings saved.');
    }

    public function resume(Request $request): RedirectResponse
    {
        Gate::authorize('newsroom.ai_manage');
        $request->validate(['engine' => ['nullable', Rule::in([NewsEngine::NEWS, NewsEngine::FOOTBALL])]]);
        $desk = $this->desk->for(new NewsEngine((string) ($request->input('engine') ?? NewsEngine::NEWS)));

        return back()->with('message', 'The '.$desk->name().($desk->resume($request->user()->id) ? ' may publish again.' : ' was not paused.'));
    }

    /** Takes an AI story off the site (archived: its page answers 410) through the workflow, as the signed-in person. */
    public function unpublish(Request $request, Article $article): RedirectResponse
    {
        Gate::authorize('newsroom.ai_manage');
        abort_unless($article->ai_generated, 403, 'Only stories written by the automated newsroom can be unpublished here.');
        if ($article->status === ArticleStatus::Archived) {
            return back()->with('message', 'That story is already unpublished.');
        }
        $input = $this->workflow->currentInput($article);
        $input['status'] = ArticleStatus::Archived->value;
        $this->workflow->update($request->user(), $article, $input, $article->revision, 'newsroom_unpublished');
        $this->audit->record('newsroom.unpublished', $article, ['by' => 'owner screen']);

        return back()->with('message', 'Story unpublished.');
    }
}
