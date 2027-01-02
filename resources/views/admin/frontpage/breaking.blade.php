@extends('layouts.admin')
@section('title', 'Breaking news')
@section('content')
<div class="admin-heading">
    <div><div class="kicker">Newsroom / Breaking news</div><h1>Breaking news</h1>
        <p>A short line shown in a bar at the top of every page until it expires or you end it. Verified breaking reports may also appear automatically. End an automatic alert to dismiss it for that article; your own alerts come first. For a running story, publish a live article and link it here.</p></div>
</div>

<form class="panel" method="post" action="{{ route('admin.breaking.store') }}">
    @csrf
    <h2>New alert</h2>
    <div class="editor-grid">
        <div>
            <label>Breaking-news line<input name="headline" maxlength="160" required value="{{ old('headline') }}" placeholder="e.g. INEC announces new date for governorship elections" data-count="120"></label>
            <label>Link to a published story (optional)<select name="article_id"><option value="">No story</option>@foreach($stories as $story)<option value="{{ $story->id }}" @selected((int) old('article_id') === $story->id)>{{ \Illuminate\Support\Str::limit($story->title, 90) }}</option>@endforeach</select></label>
            <label>…or another web address (optional)<input type="url" name="url" maxlength="500" value="{{ old('url') }}" placeholder="https://"></label>
        </div>
        <div>
            <label>Label<select name="level">@foreach(\App\Models\BreakingAlert::LEVELS as $value => $label)<option value="{{ $value }}" @selected(old('level', 'breaking') === $value)>{{ $label }}</option>@endforeach</select></label>
            <label>Show for<select name="hours">@foreach(\App\Models\BreakingAlert::DURATIONS as $hours => $label)<option value="{{ $hours }}" @selected((int) old('hours', 3) === $hours)>{{ $label }}</option>@endforeach</select></label>
        </div>
    </div>
    <button class="primary">Put it on the site</button>
</form>

<section class="panel" aria-labelledby="active-title">
    <h2 id="active-title">On the site now</h2>
    @forelse($active as $alert)
        <div class="breaking-row">
            <p><span class="pill">{{ \App\Models\BreakingAlert::LEVELS[$alert->level] ?? $alert->level }}</span> <strong>{{ $alert->headline }}</strong>
                <span class="muted">· until {{ $alert->expires_at->format('j M H:i') }} UTC · by {{ $alert->creator?->name ?? '—' }}@if($alert->link()) · <a href="{{ $alert->link() }}" target="_blank" rel="noopener">link</a>@endif</span></p>
            <form method="post" action="{{ route('admin.breaking.end', $alert) }}">@csrf<button>End now</button></form>
        </div>
    @empty
        <p class="muted">Nothing is showing.</p>
    @endforelse
</section>

@if($recent->isNotEmpty())
<section class="panel" aria-labelledby="recent-title">
    <h2 id="recent-title">Earlier alerts</h2>
    <ul class="plain-list">
        @foreach($recent as $alert)<li>{{ $alert->headline }} <span class="muted">· {{ $alert->starts_at->format('j M H:i') }}–{{ ($alert->ended_at ?? $alert->expires_at)->format('H:i') }} UTC · {{ $alert->creator?->name ?? '—' }}</span></li>@endforeach
    </ul>
</section>
@endif
@endsection
