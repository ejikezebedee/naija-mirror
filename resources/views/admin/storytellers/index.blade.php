@extends('layouts.admin')
@section('title', 'Storytellers')
@section('content')
<div class="admin-heading"><div><div class="kicker">Audience / Storytellers</div><h1>Storytellers</h1><p>People tell their own stories here. Nothing a reader sends appears on the site before you approve it.</p></div>@if($stories !== null)<div><a class="primary" href="{{ route('admin.storytellers.create') }}">Add a story</a></div>@endif</div>
@if($stories === null)
    <div class="notice">The room is not ready yet. The database is still being prepared. Try again in a few minutes.</div>
@else
@unless(\App\Support\StoryRoom::enabled())<div class="notice">The room is switched off in Publisher settings, so readers do not see it.</div>@endunless
@unless(\App\Support\StoryRoom::formOpen())<div class="notice">Readers cannot send stories now. The form is switched off in Publisher settings.</div>@endunless
@if($leftovers > 0)<form class="notice" method="post" action="{{ route('admin.storytellers.leftovers') }}">@csrf<p>A picture file of something you removed could not be deleted yet. No page of the site shows it, but whoever has the exact address of the file may still open it. The site tries again every day.</p><button>Try again now</button></form>@endif
@php($anyWaiting = $stories->contains(fn ($story) => $story->status === 'waiting'))
<form id="refuse-many" method="post" action="{{ route('admin.storytellers.refuse-many') }}">@csrf</form>
<div class="panel table-scroll">
    <h2>Stories</h2>
    <table>
        <thead><tr>@if($anyWaiting)<th scope="col">Refuse</th>@endif<th scope="col">Story</th><th scope="col">Told by</th><th scope="col">Kind</th><th scope="col">Where it is</th><th scope="col">Arrived</th></tr></thead>
        <tbody>
        @forelse($stories as $story)
            <tr>
                @if($anyWaiting)<td>@if($story->status === 'waiting')<input type="checkbox" form="refuse-many" name="stories[]" value="{{ $story->id }}" aria-label="Refuse: {{ $story->title }}">@endif</td>@endif
                <td><a href="{{ route('admin.storytellers.story', $story) }}">{{ $story->title }}</a></td>
                <td>{{ $story->teller() }}</td>
                <td>{{ $story->kindLabel() }}</td>
                <td>@if($story->status === 'waiting')<span class="pill">{{ \App\Models\StorytellerStory::STATUSES['waiting'] }}</span>@else{{ $story->placeLabel() }}@endif</td>
                <td>{{ $story->created_at->format('j M Y') }}{{ $story->from_reader ? ', from a reader' : '' }}</td>
            </tr>
        @empty
            <tr><td colspan="5">No stories yet. The room’s link appears on the site with the first story you publish. Until then readers can already open the form at <a href="{{ route('storytellers') }}">{{ route('storytellers') }}</a>.</td></tr>
        @endforelse
        </tbody>
    </table>
    @if($anyWaiting)<p><button form="refuse-many">Refuse the ticked stories</button> <span class="muted">Deleted after {{ config('site.storytellers_refused_days') }} days. Until then you can still publish them.</span></p>@endif
</div>
{{ $stories->links() }}
@if($people->isNotEmpty())
<div class="panel table-scroll">
    <h2>People</h2>
    <table>
        <thead><tr><th scope="col">Name</th><th scope="col">Place</th><th scope="col">Stories on the site</th><th scope="col">Shown</th></tr></thead>
        <tbody>
        @foreach($people as $person)
            <tr><td><a href="{{ route('admin.storytellers.person', $person) }}">{{ $person->name }}</a></td><td>{{ $person->place }}</td><td>{{ $person->stories_count }}</td><td>{{ $person->status === 'hidden' ? 'Hidden' : 'Yes' }}</td></tr>
        @endforeach
        </tbody>
    </table>
</div>
@endif
@endif
@endsection
