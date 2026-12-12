@extends('layouts.admin')
@section('title', 'Reader comments')
@section('content')
<div class="admin-heading"><div><div class="kicker">Audience / Comments</div><h1>Reader comments</h1>
    <p>A first comment from an email address, and any comment that needs a check, waits here; trusted commenters' comments appear at once. Comments are <strong>{{ $enabled ? 'switched on' : 'switched off' }}</strong> site-wide (Publisher settings) and opened per article by an editor. Email and network addresses are never stored or shown: bans use scrambled codes.</p>
</div></div>
<nav class="filter" aria-label="Comment lists">
    @foreach($tabs as $key => $label)
        <a href="{{ route('admin.comments', ['status' => $key]) }}" @if($tab === $key) aria-current="page" @endif>{{ $label }}@if(isset($counts[$key]) && $counts[$key] > 0) ({{ $counts[$key] }})@endif</a>
    @endforeach
</nav>

@if($tab === 'bans')
    @forelse($bans as $ban)
        <article class="panel">
            <p><strong>{{ \App\Models\CommentBan::TYPES[$ban->type] ?? $ban->type }}</strong> banned {{ $ban->created_at->format('Y-m-d H:i') }} UTC by {{ $ban->bannedBy?->name ?? 'a former colleague' }} · {{ $ban->expires_at ? 'until '.$ban->expires_at->format('Y-m-d H:i').' UTC' : 'permanent' }}</p>
            @if($ban->reason)<p class="muted">Reason: {{ $ban->reason }}</p>@endif
            @if($ban->comment)<p class="muted">From the comment by {{ $ban->comment->display_name }}: “{{ \Illuminate\Support\Str::limit($ban->comment->body, 140) }}”</p>@endif
            <form method="post" action="{{ route('admin.comments.bans.lift', $ban) }}">@csrf @method('DELETE')<button>Lift ban</button></form>
        </article>
    @empty
        <p>No active bans.</p>
    @endforelse
    {{ $bans->links() }}
@else
    @forelse($comments as $comment)
        @php($record = $history[$comment->email_hash] ?? collect())
        <article class="panel" id="c{{ $comment->id }}">
            <p class="muted"><strong>{{ $comment->display_name }}</strong> on <a href="{{ $comment->article?->url() }}#comments">{{ $comment->article?->title }}</a> · {{ $comment->created_at->format('Y-m-d H:i') }} UTC
                @if($comment->email_hash) · this commenter: {{ (int) ($record['approved'] ?? 0) }} published, {{ (int) ($record['rejected'] ?? 0) }} rejected, {{ (int) ($record['pending'] ?? 0) }} waiting @endif
                @if(isset($closed[$comment->article_id])) · <strong>comments closed on this story</strong>@endif
            </p>
            @if($comment->parent)<p class="muted">In reply to {{ $comment->parent->display_name }}: “{{ \Illuminate\Support\Str::limit($comment->parent->body, 120) }}”</p>@endif
            <div class="preserve">{!! $comment->bodyHtml() !!}</div>
            <div class="comment-flags">
                <span class="pill">{{ ['pending' => 'Waiting', 'approved' => 'Published', 'rejected' => 'Rejected'][$comment->status] ?? $comment->status }}</span>
                @foreach($comment->holdReasons() as $reason)<span class="pill pill-wait">{{ $reason }}</span>@endforeach
                @if($comment->report_count > 0)<span class="pill pill-wait">{{ $comment->report_count }} open report(s){{ ($uncounted = $comment->reports->where('counted', false)->count()) ? ' ('.$uncounted.' not counted: no browser check or too many from one network)' : '' }}: {{ $comment->reports->pluck('reason')->map(fn ($r) => \App\Models\CommentReport::REASONS[$r] ?? $r)->unique()->implode('; ') }}</span>@endif
            </div>
            <form method="post" action="{{ route('admin.comments.moderate', $comment) }}" class="button-row">@csrf
                @if($comment->status !== 'approved')<button name="decision" value="approved" class="primary">Publish</button>@endif
                @if($comment->status === 'approved' && $comment->report_count > 0)<button name="decision" value="approved" class="primary">Keep published (dismiss reports)</button>@endif
                @if($comment->status !== 'rejected')<button name="decision" value="rejected">Reject</button>@endif
                @if($comment->status === 'approved')<button name="decision" value="pending">Hide and keep in the queue</button>@endif
            </form>
            <details class="comment-ban">
                <summary>Ban, delete or close comments</summary>
                <form method="post" action="{{ route('admin.comments.ban', $comment) }}">@csrf
                    <label>Ban
                        <select name="type">
                            <option value="email" @disabled(! $comment->email_hash)>This email address</option>
                            <option value="ip" @disabled(! $comment->ip_hash)>This network address</option>
                            <option value="network" @disabled(! $comment->net_hash)>The wider network (IPv6 /48, for address rotation)</option>
                        </select>
                    </label>
                    <label>For
                        <select name="days"><option value="1">1 day</option><option value="7">7 days</option><option value="30" selected>30 days</option><option value="365">1 year</option><option value="">Permanently</option></select>
                    </label>
                    <label>Reason (staff only)<input name="reason" maxlength="255"></label>
                    <label class="check"><input type="checkbox" name="reject_all" value="1"> Also reject this commenter's other comments (same email address only)</label>
                    <button>Ban and reject</button>
                </form>
                <p class="muted">A network address can be shared by many readers (offices, mobile networks): prefer a short ban. A network ban stops new comments from that network; it never rejects other readers' comments. The audit log lists every comment a ban rejected and its earlier status.</p>
                @if(($waitingHere = (int) ($networkWaiting[$comment->net_hash] ?? 0)) > 1)
                    <form method="post" action="{{ route('admin.comments.reject_network_queue', $comment) }}" class="button-row">@csrf
                        <button>Reject all {{ $waitingHere }} waiting comments from this network</button>
                    </form>
                    <p class="muted">For clearing a flood. Only comments still waiting are rejected; the audit log lists each one, so a genuine reader's comment can be found and published again.</p>
                @endif
                <form method="post" action="{{ route('admin.comments.destroy', $comment) }}" class="button-row">@csrf @method('DELETE')
                    <label class="check"><input type="checkbox" name="confirm" value="1" required> Delete{{ $comment->parent_id ? '' : ' with its replies' }} permanently (cannot be undone)</label>
                    <button>Delete permanently</button>
                </form>
                @can('comments.close')
                    @if($comment->article)
                        <form method="post" action="{{ route('admin.comments.close', $comment->article) }}" class="button-row">@csrf @method('PUT')
                            <input type="hidden" name="closed" value="{{ isset($closed[$comment->article_id]) ? 0 : 1 }}">
                            <button>{{ isset($closed[$comment->article_id]) ? 'Reopen comments on this story' : 'Close comments on this story' }}</button>
                        </form>
                    @endif
                @endcan
            </details>
        </article>
    @empty
        <p>No comments in this list.</p>
    @endforelse
    {{ $comments->links() }}
@endif
@endsection
