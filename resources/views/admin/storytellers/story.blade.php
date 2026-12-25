@extends('layouts.admin')
@section('title', $story->exists ? 'Story' : 'Add a story')
@section('content')
@include('storytellers._css')
@php($status = $story->status)
@php($onSite = $story->exists && $story->onSite())
@php($seen = $story->exists ? $story->fingerprint() : null)
@php($was = fn (string $field, ?string $else = '') => is_string($typed = old($field, $else)) ? $typed : '')
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.storytellers') }}">Storytellers</a></div><h1>{{ $story->exists ? $story->title : 'Add a story' }}</h1>@if($story->exists)<p>{{ $story->placeLabel() }}</p>@endif</div>@if($onSite)<a href="{{ $story->url() }}">See it on the site</a>@endif</div>
@if($story->exists)
<section class="panel" aria-labelledby="as-read">
    <h2 id="as-read">{{ $onSite ? 'This is on the site' : 'This is what readers would see' }}</h2>
    @if($story->isMeantForReaders() && ! $onSite)<p class="notice">Readers do not see this story yet, because its picture could not be prepared. Press “Try again” below.</p>
    @elseif($status === 'published' && ! $onSite)<p class="notice">Readers do not see this story, because {{ $story->teller() }} is hidden. <a href="{{ route('admin.storytellers.person', $story->storyteller) }}">Open the person</a> to show them again.</p>@endif
    @if($date = $story->deletedOn())<p class="notice">It is deleted for good on {{ $date->format('j F Y') }}{{ $status === 'waiting' ? ' if nobody answers' : ' if you do not '.($status === 'published' ? ($story->isMeantForReaders() ? 'bring it back to the site' : 'show the person again') : 'publish it') }}.</p>@endif
    @if($status === 'waiting' && $others->contains(fn ($other) => $other->body === $story->body))<p class="notice">The same text arrived more than once. Look at the others before you decide, because the email address or the picture may have been corrected.</p>@endif
    @if($others->isNotEmpty())<p>From the same sender, or with the same text:</p>
    <ul>@foreach($others as $other)<li><a href="{{ route('admin.storytellers.story', $other) }}">{{ $other->title }}</a>, told by {{ $other->teller() }}, {{ $other->created_at->format('j M Y, H:i') }} · {{ $other->placeLabel() }}</li>@endforeach</ul>@endif
    <p class="muted">{{ $story->label() }}@if($story->tellerPlace() !== '') Place: {{ $story->tellerPlace() }}. @endif Language: {{ \App\Models\StorytellerStory::LANGUAGES[$story->language] ?? $story->language }}.</p>
    <h3 dir="auto">{{ $story->title }}</h3>
    @if($story->summary)<p dir="auto"><strong>{{ $story->summary }}</strong></p>@endif
    @if($story->picture_path)<p><img class="tale-seen" src="{{ route('admin.storytellers.picture', $story) }}" width="480" alt="{{ $story->picture_alt }}"></p>
    @elseif($story->photo())<p><img class="tale-seen" src="{{ $story->photo()->url(480) }}" width="480" alt="{{ $story->picture_alt }}"></p>
    @elseif($story->picture?->status === 'staging')<p class="notice">The picture waits in the media library until somebody else approves it.</p>
    @elseif($story->picture)<p class="notice">The picture was refused in the media library. Choose another one.</p>@endif
    @if($story->picture_path || $story->picture)<p class="muted">The picture shows: {{ $story->picture_alt ?: 'not written yet' }}. {{ $story->picture_credit }}</p>@endif
    @if($story->youtube_id)<p>Video: <a href="{{ \App\Support\YouTube::canonical($story->youtube_id) }}" rel="noopener noreferrer" target="_blank">{{ \App\Support\YouTube::canonical($story->youtube_id) }}</a></p>@endif
    <div>{!! $story->html() !!}</div>
    @if($story->storyteller?->portrait_path)<p>The portrait of {{ $story->storyteller->name }}. {{ config('newsroom.independent_approval') && $story->storyteller->portrait_by !== null ? 'Publishing this story does not approve it: somebody else must approve it in the media library first.' : 'Readers see it when a story of this person is on the site.' }}</p>
    <p><img class="tale-seen" src="{{ route('admin.storytellers.person.picture', $story->storyteller) }}" width="160" alt="Portrait of {{ $story->storyteller->name }}"></p>@endif
    @if($status !== 'published' && \App\Support\CommentText::looksLikePersonalData($story->title.' '.$story->summary.' '.$story->body))<p class="notice" role="note">This text seems to contain a phone number or an email address. Take it out before you publish.</p>@endif
    @if($story->missing() !== [])<p class="notice">Still needed: {{ implode(', ', $story->missing()) }}.</p>
    @elseif($status !== 'published' || ($story->isMeantForReaders() && ! $onSite))
        <form method="post" action="{{ route('admin.storytellers.publish', $story) }}" data-once>@csrf<input type="hidden" name="seen" value="{{ $seen }}"><button class="primary">{{ ['waiting' => 'Approve and publish', 'published' => 'Try again'][$status] ?? 'Publish' }}</button> <span class="muted">Publishes exactly the text above. Save your changes below first.</span></form>
    @endif
    @if($status === 'published')<form method="post" action="{{ route('admin.storytellers.unpublish', $story) }}">@csrf<button>Take it off the site</button> <span class="muted">The picture goes off the site too. You keep both here and can publish them again{{ $story->from_reader ? ' for '.config('site.storytellers_unpublished_days').' days. Then they are deleted' : '' }}.</span></form>@endif
    @if($status === 'waiting')<form method="post" action="{{ route('admin.storytellers.refuse', $story) }}">@csrf<button>Refuse</button> <span class="muted">Deleted after {{ config('site.storytellers_refused_days') }} days. The reader gets no message, so write to them if you want to.</span></form>@endif
    <details class="remove-story"><summary>Remove for good</summary>
        <form method="post" action="{{ route('admin.storytellers.remove', $story) }}">@csrf<p>The story, its picture and the sender’s email address are deleted at once.@if($lastOf) {{ $lastOf->name }} has no other story, so the name, the place, the portrait and the page of this person are deleted too.@endif You cannot bring them back.</p>@include('admin.storytellers._others')@if($story->senderUnknown())<p>{{ \App\Models\StorytellerStory::UNKNOWN_SENDER }}</p>@endif<button class="danger">Yes, remove it for good</button></form>
    </details>
</section>
@if($story->from_reader)
<section class="panel" aria-labelledby="sender">
    <h2 id="sender">From a reader</h2>
    <dl class="contact-list">
        <dt>Email</dt><dd>@if($story->email)<a href="mailto:{{ rawurlencode($story->email) }}?subject={{ rawurlencode('Your story: '.$story->title) }}">{{ $story->email }}</a>@else Deleted, as the privacy page promises @endif</dd>
        <dt>Arrived</dt><dd>{{ $story->created_at->format('j F Y') }}</dd>
        <dt>They ticked</dt><dd>It is their own story and we may publish it. They are 18 or older.</dd>
    </dl>
    <p class="muted">Only you and other editors see this address. It is never on the site.</p>
</section>
@endif
@endif
<form class="panel" method="post" enctype="multipart/form-data" data-once action="{{ $story->exists ? route('admin.storytellers.update', $story) : route('admin.storytellers.store') }}">
    @csrf @if($story->exists)@method('PUT')<input type="hidden" name="seen" value="{{ $seen }}">@endif
    <h2>{{ $story->exists ? 'Change it' : 'The story' }}</h2>
    <label>Who tells it<select name="storyteller_id"><option value="">A new person (write the name below)</option>@foreach($people as $id => $name)<option value="{{ $id }}" @selected($was('storyteller_id', (string) $story->storyteller_id) === (string) $id)>{{ $name }}</option>@endforeach</select></label>
    @if($lastOf?->from_reader)<p class="muted">If you give this story to somebody else, {{ $lastOf->name }} has no story left and is deleted with the portrait.</p>@endif
    <label>Name of a new person, as readers will see it<input name="name" maxlength="80" value="{{ $was('name', $story->name) }}"></label>
    <label>Place of a new person<input name="place" maxlength="100" value="{{ $was('place', $story->place) }}"></label>
    <label>Title<input name="title" required maxlength="160" value="{{ $was('title', $story->title) }}"></label>
    <label>One or two lines about it (optional; also shown on WhatsApp)<textarea name="summary" rows="2" maxlength="300">{{ $was('summary', $story->summary) }}</textarea></label>
    <label>The story, with an empty line between paragraphs<textarea name="body" rows="16" required maxlength="{{ \App\Models\StorytellerStory::MOST }}">{{ $was('body', $story->body) }}</textarea></label>
    <label>Kind<select name="kind">@foreach(\App\Models\StorytellerStory::KINDS as $value => $label)<option value="{{ $value }}" @selected($was('kind', $story->kind) === $value)>{{ $label }}</option>@endforeach</select></label>
    <label>Language<select name="language">@foreach(\App\Models\StorytellerStory::LANGUAGES as $value => $label)<option value="{{ $value }}" @selected($was('language', $story->language) === $value)>{{ $label }}</option>@endforeach</select></label>
    <label>{{ $story->picture_path || $story->picture ? 'Another picture (it replaces the one above)' : 'Picture (optional)' }}<input type="file" name="picture" accept="image/jpeg,image/png,image/webp" data-shrink></label>
    @if($story->picture_path || $story->picture)<label class="check"><input type="checkbox" name="remove_picture" value="1"> Take the picture away</label>@endif
    <label>What the picture shows<input name="picture_alt" maxlength="200" value="{{ $was('picture_alt', $story->picture_alt) }}"></label>
    <label>Who made the picture (optional)<input name="picture_credit" maxlength="160" value="{{ $was('picture_credit', $story->picture_credit) }}"></label>
    <label>YouTube video (optional)<input name="youtube" maxlength="300" placeholder="https://www.youtube.com/watch?v=…" value="{{ $was('youtube', $story->youtube_id ? \App\Support\YouTube::canonical($story->youtube_id) : '') }}"></label>
    <button class="primary">Save</button>
    <p class="muted">{{ $onSite ? 'Readers see your change at once.' : 'Readers do not see it until you publish it.' }}</p>
</form>
@endsection
