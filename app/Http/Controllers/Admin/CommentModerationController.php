<?php

namespace App\Http\Controllers\Admin;

use App\Models\Article;
use App\Models\Comment;
use App\Models\CommentBan;
use App\Models\CommentReport;
use App\Models\CommentThread;
use App\Models\Setting;
use App\Services\AuditLogger;
use App\Support\PageCache;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Newsroom screen for reader comments: the moderation queue, reports, bans and closing discussions.
 * Every decision is written to the audit log. Moderators never see email or network addresses: bans use
 * the keyed one-way codes stored with the comment.
 */
class CommentModerationController
{
    private const TABS = [
        'pending' => 'Awaiting moderation',
        'reported' => 'Reported',
        'approved' => 'Published',
        'rejected' => 'Rejected',
        'bans' => 'Bans',
    ];

    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): View
    {
        Gate::authorize('comments.moderate');
        $tab = $request->validate(['status' => ['nullable', Rule::in(array_keys(self::TABS))]])['status'] ?? 'pending';

        if ($tab === 'bans') {
            return view('admin.audience.comments', $this->common($tab) + [
                'bans' => CommentBan::query()->active()->with(['bannedBy', 'comment'])->latest()->paginate(30)->withQueryString(),
            ]);
        }

        $query = Comment::query()->with(['article', 'parent', 'reports' => fn ($q) => $q->whereNull('reviewed_at')]);
        $tab === 'reported' ? $query->where('report_count', '>', 0)->orderByDesc('report_count') : $query->where('status', $tab);
        $comments = $query->latest()->paginate(30)->withQueryString();

        // Each commenter's record (by the one-way code of their email), so moderators can judge quickly.
        $hashes = $comments->getCollection()->pluck('email_hash')->filter()->unique()->values();
        $history = $hashes->isEmpty() ? collect() : Comment::query()->whereIn('email_hash', $hashes)
            ->selectRaw('email_hash, status, COUNT(*) AS total')->groupBy('email_hash', 'status')->get()
            ->groupBy('email_hash')->map(fn ($rows) => $rows->pluck('total', 'status'));
        // How many comments wait from each comment's wider network, so a flood can be cleared in one step.
        $netHashes = $comments->getCollection()->pluck('net_hash')->filter()->unique()->values();
        $networkWaiting = $netHashes->isEmpty() ? collect() : Comment::query()->whereIn('net_hash', $netHashes)
            ->where('status', Comment::PENDING)->selectRaw('net_hash, COUNT(*) AS total')->groupBy('net_hash')->pluck('total', 'net_hash');
        // Closed by a moderator or by age (same rule as the public page).
        $closed = $comments->getCollection()->pluck('article')->filter()->unique('id')
            ->filter(fn (Article $article) => CommentThread::isClosed($article))->pluck('id')->flip();

        return view('admin.audience.comments', $this->common($tab) + [
            'comments' => $comments,
            'history' => $history,
            'networkWaiting' => $networkWaiting,
            'closed' => $closed,
        ]);
    }

    public function moderate(Request $request, Comment $comment): RedirectResponse
    {
        Gate::authorize('comments.moderate');
        $data = $request->validate(['decision' => ['required', Rule::in([Comment::APPROVED, Comment::REJECTED, Comment::PENDING])]]);

        DB::transaction(function () use ($comment, $data, $request) {
            $comment->update([
                'status' => $data['decision'],
                'held_reason' => $data['decision'] === Comment::PENDING ? 'manual' : null,
                'report_count' => $data['decision'] === Comment::PENDING ? $comment->report_count : 0,
                'moderated_by' => $request->user()->id,
                'moderated_at' => now(),
            ]);
            if ($data['decision'] !== Comment::PENDING) {
                $comment->reports()->whereNull('reviewed_at')->update(['reviewed_at' => now()]);
            }
        });
        $this->audit->record('comment.'.$data['decision'], $comment, ['article_id' => $comment->article_id]);

        $label = [Comment::APPROVED => 'published', Comment::REJECTED => 'rejected', Comment::PENDING => 'returned to the queue'][$data['decision']];

        return back()->with('message', 'Comment '.$label.'.');
    }

    public function destroy(Request $request, Comment $comment): RedirectResponse
    {
        Gate::authorize('comments.moderate');
        $request->validate(['confirm' => ['accepted']], ['confirm.accepted' => 'Tick the box to confirm that the comment should be deleted permanently.']);
        $replies = $comment->replies()->count();
        $this->audit->record('comment.deleted', 'Comment #'.$comment->id, ['article_id' => $comment->article_id, 'replies_deleted' => $replies]);
        $comment->delete(); // replies and reports go with it (foreign keys)

        return back()->with('message', $replies > 0 ? "Comment and {$replies} repl".($replies === 1 ? 'y' : 'ies').' deleted.' : 'Comment deleted.');
    }

    public function ban(Request $request, Comment $comment): RedirectResponse
    {
        Gate::authorize('comments.moderate');
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(CommentBan::TYPES))],
            'days' => ['nullable', 'integer', Rule::in([1, 7, 30, 365])],
            'reason' => ['nullable', 'string', 'max:255'],
            'reject_all' => ['nullable', 'boolean'],
        ]);
        $hash = match ($data['type']) {
            'email' => $comment->email_hash,
            'ip' => $comment->ip_hash,
            default => $comment->net_hash,
        };
        if ($hash === null) {
            return back()->withErrors(['ban' => 'This comment has no '.mb_strtolower(CommentBan::TYPES[$data['type']]).' code (older comment, or removed after '.(int) config('comments.ip_retention_days').' days).']);
        }

        $actor = $request->user()->id;
        [$ban, $rejected] = DB::transaction(function () use ($data, $hash, $comment, $actor) {
            $ban = CommentBan::query()->updateOrCreate(['type' => $data['type'], 'value_hash' => $hash], [
                'reason' => $data['reason'] ?? null,
                'comment_id' => $comment->id,
                'banned_by' => $actor,
                'expires_at' => filled($data['days'] ?? null) ? now()->addDays((int) $data['days']) : null,
            ]);

            // "Reject their other comments" only ever means the same person: the same email code. A network ban
            // blocks new comments from that network, but never rejects other readers who share the address.
            $targets = Comment::query()->where('status', '!=', Comment::REJECTED)
                ->where(fn ($q) => $q->whereKey($comment->id)->when(($data['reject_all'] ?? false) && $comment->email_hash !== null,
                    fn ($q) => $q->orWhere('email_hash', $comment->email_hash)))
                ->pluck('status', 'id')->all();
            if ($targets !== []) {
                Comment::query()->whereKey(array_keys($targets))->update([
                    'status' => Comment::REJECTED, 'held_reason' => null, 'report_count' => 0, 'moderated_by' => $actor, 'moderated_at' => now(),
                ]);
            }
            // The banned comment's reports are dealt with: it leaves the Reported list.
            CommentReport::query()->whereIn('comment_id', array_merge([$comment->id], array_keys($targets)))->whereNull('reviewed_at')->update(['reviewed_at' => now()]);
            Comment::query()->whereKey($comment->id)->update(['report_count' => 0]);

            return [$ban, $targets];
        });
        // The bulk update above skips Comment's model events: the stories of the rejected comments drop their cached page.
        PageCache::forgetStories(Comment::query()->whereKey(array_keys($rejected))->pluck('article_id')->all());

        // The previous status of every rejected comment, so the moderation can be checked and undone by hand.
        $this->audit->record('comment.banned', $ban, [
            'type' => $data['type'], 'comment_id' => $comment->id, 'days' => $data['days'] ?? null,
            'comments_rejected' => count($rejected), 'rejected' => $rejected,
        ]);

        return back()->with('message', CommentBan::TYPES[$data['type']].' banned'.($data['days'] ?? null ? ' for '.$data['days'].' day(s)' : '').'; '.count($rejected).' comment(s) by this commenter rejected.');
    }

    /**
     * Clearing a flood: reject every comment still waiting for a moderator from this comment's wider network (its
     * network code). Only waiting comments change, published ones never; the audit log lists every comment rejected,
     * so a genuine reader's comment caught by it can be found and published by hand.
     */
    public function rejectWaitingFromNetwork(Request $request, Comment $comment): RedirectResponse
    {
        Gate::authorize('comments.moderate');
        if ($comment->net_hash === null) {
            return back()->withErrors(['ban' => 'This comment has no network code (older comment, or removed after '.(int) config('comments.ip_retention_days').' days).']);
        }

        $actor = $request->user()->id;
        $rejected = DB::transaction(function () use ($comment, $actor) {
            $ids = Comment::query()->where('net_hash', $comment->net_hash)->where('status', Comment::PENDING)->pluck('id')->all();
            if ($ids !== []) {
                Comment::query()->whereKey($ids)->update([
                    'status' => Comment::REJECTED, 'held_reason' => null, 'report_count' => 0, 'moderated_by' => $actor, 'moderated_at' => now(),
                ]);
                CommentReport::query()->whereIn('comment_id', $ids)->whereNull('reviewed_at')->update(['reviewed_at' => now()]);
            }

            return $ids;
        });
        $this->audit->record('comment.network_queue_rejected', $comment, [
            'article_id' => $comment->article_id, 'comments_rejected' => count($rejected), 'rejected' => $rejected,
        ]);

        return back()->with('message', count($rejected).' waiting comment(s) from this network rejected.');
    }

    public function lift(CommentBan $ban): RedirectResponse
    {
        Gate::authorize('comments.moderate');
        $this->audit->record('comment.ban_lifted', 'Comment ban #'.$ban->id, ['type' => $ban->type]);
        $ban->delete();

        return back()->with('message', 'Ban lifted.');
    }

    public function close(Request $request, Article $article): RedirectResponse
    {
        Gate::authorize('comments.close');
        $closing = $request->validate(['closed' => ['required', 'boolean']])['closed'];

        // Reopening also overrides automatic closing by age (comments.close_after_days).
        CommentThread::query()->updateOrCreate(['article_id' => $article->id], [
            'closed_at' => $closing ? now() : null,
            'closed_by' => $closing ? $request->user()->id : null,
            'reopened_at' => $closing ? null : now(),
        ]);
        $this->audit->record($closing ? 'comment.thread_closed' : 'comment.thread_reopened', $article);

        return back()->with('message', ($closing ? 'Comments closed on "' : 'Comments reopened on "').$article->title.'".');
    }

    /** @return array<string, mixed> */
    private function common(string $tab): array
    {
        return [
            'tab' => $tab,
            'tabs' => self::TABS,
            'enabled' => (bool) Setting::get('features.comments', false),
            'counts' => [
                'pending' => Comment::query()->where('status', Comment::PENDING)->count(),
                'reported' => Comment::query()->where('report_count', '>', 0)->count(),
            ],
        ];
    }
}
