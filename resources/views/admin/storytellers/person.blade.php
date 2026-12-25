@extends('layouts.admin')
@section('title', $person->name)
@section('content')
@include('storytellers._css')
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.storytellers') }}">Storytellers</a></div><h1>{{ $person->name }}</h1></div></div>
@if($stories->isEmpty())<p class="notice">This person has no story. The name, the place and the portrait are deleted{{ $person->deletedOn() ? ' on '.$person->deletedOn()->format('j F Y') : ' by the next daily clean-up' }}, unless you give this person a story before then.</p>@endif
<form class="panel" method="post" enctype="multipart/form-data" data-once action="{{ route('admin.storytellers.person.update', $person) }}">
    @csrf @method('PUT')
    <label>Name readers see<input name="name" required maxlength="80" value="{{ old('name', $person->name) }}"></label>
    <label>Place<input name="place" maxlength="100" value="{{ old('place', $person->place) }}"></label>
    <label>A few lines about this person (optional)<textarea name="about" rows="4" maxlength="1000">{{ old('about', $person->about) }}</textarea></label>
    @if($person->portrait?->isPublic())<p><img class="tale-seen" src="{{ $person->portrait->url(320) }}" width="160" alt="Portrait now"></p><label class="check"><input type="checkbox" name="remove_portrait" value="1"> Take the portrait away</label>
    @elseif($person->portrait_path)<p><img class="tale-seen" src="{{ route('admin.storytellers.person.picture', $person) }}" width="160" alt="Portrait now"></p><p class="muted">Readers cannot see this portrait, because {{ $person->portraitFailed() ? 'it could not be prepared. Press “Save” to try again.' : 'no story of this person is on the site.' }}</p><label class="check"><input type="checkbox" name="remove_portrait" value="1"> Take the portrait away</label>
    @elseif($person->portrait?->status === 'staging')<p class="notice">The portrait waits for approval in the media library.</p>
    @elseif($person->portrait)<p class="notice">The portrait was refused in the media library. Choose another one.</p>@endif
    <label>Portrait (optional)<input type="file" name="portrait" accept="image/jpeg,image/png,image/webp" data-shrink></label>
    <label>Web address: {{ route('storytellers') }}/<input name="slug" required maxlength="90" value="{{ old('slug', $person->slug) }}"></label>
    <p class="muted">Change the web address only when you must, for example for a new pen name. Links that people already shared stop working.</p>
    <label>On the site<select name="status"><option value="shown" @selected(old('status', $person->status) === 'shown')>Shown</option><option value="hidden" @selected(old('status', $person->status) === 'hidden')>Hidden, with every story</option></select></label>
    <p class="muted">Hidden: the page, the stories and the pictures go off the site at once. A story that a reader sent is deleted for good after {{ config('site.storytellers_unpublished_days') }} days if you do not show the person again.</p>
    <button class="primary">Save</button>
</form>
<section class="panel" aria-labelledby="their-stories">
    <h2 id="their-stories">Stories</h2>
    <ul>@forelse($stories as $story)<li><a href="{{ route('admin.storytellers.story', $story) }}">{{ $story->title }}</a> · {{ $story->placeLabel() }}</li>@empty<li>None.</li>@endforelse</ul>
    <details class="remove-story"><summary>Remove this person for good</summary>
        <form method="post" action="{{ route('admin.storytellers.person.remove', $person) }}">@csrf @method('DELETE')<p>The name, the portrait and all {{ $stories->count() }} stories with their pictures are deleted at once. You cannot bring them back.</p>@include('admin.storytellers._others')@if($stories->contains(fn ($one) => $one->senderUnknown()))<p>{{ \App\Models\StorytellerStory::UNKNOWN_SENDER }}</p>@endif<button class="danger">Yes, remove everything</button></form>
    </details>
</section>
@endsection
