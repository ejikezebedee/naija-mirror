@extends('layouts.admin')
@section('title', 'Overview')
@section('content')
<div class="admin-heading">
    <div><div class="kicker">Newsroom / Overview</div><h1>Publishing overview</h1><p>Workflow, review queue and items needing attention.</p></div>
    @can('articles.create')<a class="primary" href="{{ route('admin.create') }}">+ New article</a> <a class="primary" href="{{ route('admin.create', ['kind' => 'podcast']) }}">+ New podcast episode</a> <a class="primary" href="{{ route('admin.post-video') }}">+ Post a video</a>@endcan
</div>
<div class="metrics">
    @foreach($counts as $label => $value)
        <div class="panel metric"><small>{{ $label }}</small><strong>{{ number_format($value) }}</strong></div>
    @endforeach
</div>
@if($myAssignments->isNotEmpty())
<div class="panel">
    <div class="admin-heading"><h2>My assignments</h2><a href="{{ route('admin.assignments') }}">All my work →</a></div>
    <ul class="plain-list">
        @foreach($myAssignments as $job)
            <li><a href="{{ route('admin.assignments', ['open' => $job->id]) }}#assignment-{{ $job->id }}">{{ $job->title }}</a>
                <span class="muted">· {{ \App\Models\Assignment::TYPES[$job->type] ?? $job->type }}@if($job->desk) · {{ $job->desk->name }}@endif @if($job->due_at)· due {{ $job->due_at->format('D j M, H:i') }}@endif</span>
                @if($job->isOverdue())<span class="pill">Overdue</span>@endif</li>
        @endforeach
    </ul>
</div>
@endif
<div class="editor-grid">
    <div>
        <div class="panel">
            <div class="admin-heading"><h2>Awaiting review</h2><a href="{{ route('admin.articles', ['status' => 'review']) }}">All in review →</a></div>
            <div class="table-scroll"><table>
                <thead><tr><th scope="col">Article</th><th scope="col">Author</th><th scope="col">Submitted (UTC)</th><th scope="col">Approval</th></tr></thead>
                <tbody>
                @forelse($inReview as $a)
                    <tr>
                        <td><a href="{{ route('admin.edit', $a) }}">{{ $a->title }}</a></td>
                        <td>{{ $a->author->name }}</td>
                        <td>{{ $a->updated_at->format('Y-m-d H:i') }}</td>
                        <td>@if($readyToPublish->contains('id', $a->id))<span class="pill pill-ok">Approved · ready</span>@else<span class="pill">Needs review</span>@endif</td>
                    </tr>
                @empty
                    <tr><td colspan="4">Nothing is waiting for review.</td></tr>
                @endforelse
                </tbody>
            </table></div>
        </div>
        <div class="panel">
            <div class="admin-heading"><h2>Recently edited</h2><a href="{{ route('admin.articles') }}">All articles →</a></div>
            <div class="table-scroll"><table>
                <thead><tr><th scope="col">Article</th><th scope="col">Section</th><th scope="col">Status</th><th scope="col">Updated (UTC)</th></tr></thead>
                <tbody>
                @forelse($recent as $a)
                    <tr><td><a href="{{ route('admin.edit', $a) }}">{{ $a->title }}</a></td><td>{{ $a->category->name }}</td><td>@include('admin.partials.status', ['article' => $a])</td><td>{{ $a->updated_at->format('Y-m-d H:i') }}</td></tr>
                @empty
                    <tr><td colspan="4">No articles yet.</td></tr>
                @endforelse
                </tbody>
            </table></div>
        </div>
    </div>
    <div>
        <div class="panel">
            <h2>Needs attention</h2>
            <ul class="plain-list">
                @if(! is_null($mediaPending))<li><a href="{{ route('admin.media', ['status' => 'staging']) }}">{{ $mediaPending }} image(s) awaiting approval</a></li>@endif
                @if(! is_null($commentsPending))<li><a href="{{ route('admin.comments') }}">{{ $commentsPending }} comment(s) awaiting moderation</a></li>@endif
                @if(! auth()->user()->hasMfa())<li class="error">Two-step verification is not enabled on your account.</li>@endif
            </ul>
        </div>
        @if(! is_null($requests30))
            <div class="panel">
                <h2>Article requests, 30 days</h2>
                <p class="metric"><strong>{{ number_format($requests30) }}</strong></p>
                <p class="muted">First-party count of article page requests, including repeat visits and automated traffic. Not unique visitors. <a href="{{ route('admin.analytics') }}">Details →</a></p>
            </div>
        @endif
        <div class="panel">
            <h2>Search readiness</h2>
            <p>Site indexing: <strong>{{ config('site.indexable') ? 'Enabled' : 'Disabled (development)' }}</strong></p>
            <p><a href="{{ route('sitemap') }}">Sitemap index</a> · <a href="{{ route('sitemap.news') }}">News sitemap</a> · <a href="{{ route('feed') }}">RSS</a></p>
            @can('seo.manage')<p><a href="{{ route('admin.seo') }}">Open the SEO audit →</a></p>@endcan
        </div>
    </div>
</div>
@endsection
