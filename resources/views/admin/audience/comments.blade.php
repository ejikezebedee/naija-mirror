@extends('layouts.admin')
@section('title', 'Reader comments')
@section('content')
<div class="admin-heading"><div><div class="kicker">Audience / Comments</div><h1>Reader comments</h1><p>Pre-moderated. Nothing appears publicly until approved. Comments are {{ \App\Models\Setting::get('features.comments', false) ? 'enabled' : 'disabled' }} site-wide (Publisher settings) and per article.</p></div></div>
<nav class="filter" aria-label="Comment status">
    @foreach(['pending' => 'Awaiting moderation', 'approved' => 'Approved', 'rejected' => 'Rejected'] as $key => $label)
        <a href="{{ route('admin.comments', ['status' => $key]) }}" @if($status === $key) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
</nav>
@forelse($comments as $comment)
    <article class="panel">
        <p class="muted"><strong>{{ $comment->display_name }}</strong> on <a href="{{ $comment->article->url() }}">{{ $comment->article->title }}</a> · {{ $comment->created_at->format('Y-m-d H:i') }} UTC</p>
        <p class="preserve">{{ $comment->body }}</p>
        @if($comment->status === 'pending')
            <form method="post" action="{{ route('admin.comments.moderate', $comment) }}" class="button-row">@csrf
                <button name="decision" value="approved" class="primary">Approve</button>
                <button name="decision" value="rejected">Reject</button>
            </form>
        @endif
    </article>
@empty
    <p>No comments in this queue.</p>
@endforelse
{{ $comments->links() }}
@endsection
