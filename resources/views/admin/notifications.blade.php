@extends('layouts.admin')
@section('title', 'Notifications')
@section('content')
<div class="admin-heading">
    <div><div class="kicker">Newsroom / Notifications</div><h1>Notifications</h1>
        <p>Assignments, review requests and decisions, complaints and community reports for you. Want copies by email? Turn it on in <a href="{{ route('admin.account') }}">your account</a>.</p></div>
    <form method="post" action="{{ route('admin.notifications.read') }}">@csrf<button>Mark all as read</button></form>
</div>
@if($notifications->isEmpty())
    <div class="panel"><p>Nothing yet.</p></div>
@else
<ul class="panel plain-list notification-list">
    @foreach($notifications as $n)
        <li class="{{ $n->read_at ? 'read' : 'unread' }}">
            <a href="{{ route('admin.notifications.open', $n->id) }}">@unless($n->read_at)<span class="pill">new</span> @endunless{{ $n->data['title'] ?? '' }}</a>
            <span class="muted">· {{ \App\Notifications\NewsroomNotice::KINDS[$n->data['kind'] ?? ''] ?? 'Notice' }} · {{ $n->created_at->diffForHumans() }}</span>
        </li>
    @endforeach
</ul>
{{ $notifications->links() }}
@endif
@endsection
