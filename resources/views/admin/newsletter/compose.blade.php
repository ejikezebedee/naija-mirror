@extends('layouts.admin')
@section('title', $campaign->exists ? $campaign->subject : 'New newsletter issue')
@section('content')
@php($draft = ! $campaign->exists || $campaign->status === 'draft')
@php($chosen = array_map('intval', $campaign->article_ids ?? []))
<div class="admin-heading">
    <div><div class="kicker">Audience / Newsletter</div><h1>{{ $campaign->exists ? $campaign->subject : 'New issue' }}</h1>
        @if($campaign->exists)<p><span class="pill">{{ \App\Models\NewsletterCampaign::STATUSES[$campaign->status] }}</span>@if($campaign->status !== 'draft') {{ number_format($campaign->sent_count) }} sent · {{ $campaign->failed_count }} failed @if($campaign->recipients)of {{ number_format($campaign->recipients) }}@endif @endif</p>@endif</div>
    <a href="{{ route('admin.newsletter.campaigns') }}">← All issues</a>
</div>

@if($campaign->exists)
<section class="panel" aria-labelledby="nl-actions">
    <h2 id="nl-actions" class="sr">Actions</h2>
    <div class="filter">
        <a href="{{ route('admin.newsletter.preview', $campaign) }}" target="_blank" rel="noopener">Preview the email ↗</a>
        <form method="post" action="{{ route('admin.newsletter.test', $campaign) }}">@csrf<button>Send a test to me</button></form>
        @if(in_array($campaign->status, ['draft', 'sending'], true))<form method="post" action="{{ route('admin.newsletter.cancel', $campaign) }}">@csrf<button>{{ $campaign->status === 'draft' ? 'Discard draft' : 'Stop sending' }}</button></form>@endif
    </div>
    @if($draft)
    <form method="post" action="{{ route('admin.newsletter.send', $campaign) }}" class="filter">
        @csrf
        <label class="check"><input type="checkbox" name="confirm" value="1" required> Send this issue now to all {{ number_format($confirmed) }} confirmed subscribers</label>
        <button class="primary">Send</button>
    </form>
    @endif
</section>
@endif

@if($draft)
<form method="post" action="{{ $campaign->exists ? route('admin.newsletter.update', $campaign) : route('admin.newsletter.store') }}" class="panel">
    @csrf @if($campaign->exists) @method('put') @endif
    <div class="editor-grid">
        <div>
            <label>Subject line<input name="subject" maxlength="150" required value="{{ old('subject', $campaign->subject) }}" data-count="70" placeholder="e.g. The Mirror briefing: budget, elections and the week ahead"></label>
            <label>Preview text (shown next to the subject in the inbox, optional)<input name="preheader" maxlength="200" value="{{ old('preheader', $campaign->preheader) }}"></label>
            <label>Introduction (optional)<textarea name="intro" rows="6" maxlength="5000">{{ old('intro', $campaign->intro) }}</textarea></label>
            <fieldset class="checks"><legend>Sponsor slot (optional, labelled "Sponsored")</legend>
                <label>Sponsor<input name="sponsor_name" maxlength="120" value="{{ old('sponsor_name', $campaign->sponsor_name) }}"></label>
                <label>Text<textarea name="sponsor_text" rows="2" maxlength="400">{{ old('sponsor_text', $campaign->sponsor_text) }}</textarea></label>
                <label>Link (https://)<input type="url" name="sponsor_url" maxlength="2048" value="{{ old('sponsor_url', $campaign->sponsor_url) }}"></label>
            </fieldset>
        </div>
        <div>
            <p><strong>Stories</strong> <span class="muted">Number up to {{ \App\Models\NewsletterCampaign::MAX_STORIES }} (1 = first); drag rows to reorder.</span></p>
            <div class="table-scroll"><table data-sortable="stories">
                <thead><tr><th scope="col">No.</th><th scope="col">Story</th></tr></thead>
                <tbody>
                @foreach($recent->sortBy(fn ($a) => ($i = array_search($a->id, $chosen, true)) === false ? 100 : $i) as $story)
                    @php($pos = array_search($story->id, $chosen, true))
                    <tr draggable="true" data-sort-row><td><input class="pos" type="number" name="stories[{{ $story->id }}]" min="0" max="99" value="{{ $pos === false ? '' : $pos + 1 }}" data-sort-position aria-label="Position of {{ $story->title }}"></td>
                        <td>{{ $story->title }} <span class="muted">{{ $story->publish_at?->format('j M') }}</span></td></tr>
                @endforeach
                </tbody>
            </table></div>
        </div>
    </div>
    <button class="primary">Save draft</button>
</form>
@endif
@endsection
