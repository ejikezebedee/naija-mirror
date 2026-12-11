<?php

namespace App\Http\Controllers\Admin;

use App\Models\Article;
use App\Models\Comment;
use App\Models\CommentBan;
use App\Models\CommentThread;
use App\Models\Setting;
use App\Services\AuditLogger;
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
        $articleIds = $comments->getCollection()->pluck('article_id')->unique();

        return view('admin.audience.comments', $this->common($tab) + [
            'comments' => $comments,
            'history' => $history,
            'closed' => CommentThread::query()->whereIn('article_id', $articleIds)->whereNotNull('closed_at')->pluck('article_id')->flip(),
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
        $hash = $data['type'] === 'email' ? $comment->email_hash : $comment->ip_hash;
        if ($hash === null) {
            return back()->withErrors(['ban' => 'This comment has no '.mb_strtolower(CommentBan::TYPES[$data['type']]).' code (older comment, or removed after '.(int) config('comments.ip_retention_days').' days).']);
        }

        $ban = CommentBan::query()->updateOrCreate(['type' => $data['type'], 'value_hash' => $hash], [
            'reason' => $data['reason'] ?? null,
            'comment_id' => $comment->id,
            'banned_by' => $request->user()->id,
            'expires_at' => filled($data['days'] ?? null) ? now()->addDays((int) $data['days']) : null,
        ]);

        $column = $data['type'] === 'email' ? 'email_hash' : 'ip_hash';
        $rejected = Comment::query()->where($column, $hash)->where('status', '!=', Comment::REJECTED)
            ->when(! ($data['reject_all'] ?? false), fn ($q) => $q->whereKey($comment->id))
            ->update(['status' => Comment::REJECTED, 'held_reason' => null, 'moderated_by' => $request->user()->id, 'moderated_at' => now()]);

        $this->audit->record('comment.banned', $ban, [
            'type' => $data['type'], 'comment_id' => $comment->id, 'days' => $data['days'] ?? null, 'comments_rejected' => $rejected,
        ]);

        return back()->with('message', CommentBan::TYPES[$data['type']].' banned'.($data['days'] ?? null ? ' for '.$data['days'].' day(s)' : '').'; '.$rejected.' comment(s) rejected.');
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

        CommentThread::query()->updateOrCreate(['article_id' => $article->id], [
            'closed_at' => $closing ? now() : null,
            'closed_by' => $closing ? $request->user()->id : null,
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
