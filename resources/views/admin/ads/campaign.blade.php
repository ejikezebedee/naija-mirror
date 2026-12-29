@extends('layouts.admin')
@section('title', $campaign->exists ? $campaign->name : 'New campaign')
@section('content')
@php($money = fn ($kobo) => \App\Models\AdInvoice::money((int) $kobo))
<div class="admin-heading">
    <div><div class="kicker">Commercial / Advertising</div><h1>{{ $campaign->exists ? $campaign->name : 'New campaign' }}</h1>
        @if($campaign->exists)<p><span class="pill">{{ $campaign->statusLabel() }}</span> {{ $campaign->advertiser->name }}@if($campaign->approver) · approved by {{ $campaign->approver->name }} on {{ $campaign->approved_at->format('j M Y') }}@endif
            @if($campaign->rejection_reason)<br><strong>Rejected:</strong> {{ $campaign->rejection_reason }}@endif
            @if($campaign->fromPortal())<br><strong>Booked by the advertiser in the portal.</strong>@if($campaign->rate_kobo === 0) Enter the agreed price (rate) and save before approving.@endif @endif</p>@endif</div>
    <a href="{{ route('admin.ads') }}">← All campaigns</a>
</div>

@if($campaign->exists)
<section class="panel" aria-labelledby="camp-actions">
    <h2 id="camp-actions" class="sr">Campaign actions</h2>
    <div class="metrics">
        <div class="metric"><span class="kicker">Viewable impressions</span><strong>{{ number_format($total['impressions']) }}</strong>@if($campaign->impression_cap)<small>of {{ number_format($campaign->impression_cap) }} booked</small>@endif</div>
        <div class="metric"><span class="kicker">Clicks</span><strong>{{ number_format($total['clicks']) }}</strong><small>{{ $total['impressions'] ? number_format(100 * $total['clicks'] / $total['impressions'], 2).'% click-through' : '' }}</small></div>
        <div class="metric"><span class="kicker">Delivered value</span><strong>{{ $money($earned) }}</strong><small>{{ \App\Models\AdCampaign::PRICING[$campaign->pricing] }}@if($campaign->budget_kobo) · budget {{ $money($campaign->budget_kobo) }}@endif</small></div>
    </div>
    <div class="filter">
        @if(in_array($campaign->status, ['draft', 'rejected'], true))<form method="post" action="{{ route('admin.ads.transition', [$campaign, 'submit']) }}">@csrf<button class="primary">Send for approval</button></form>@endif
        @if($canApprove && $campaign->status === 'pending')<form method="post" action="{{ route('admin.ads.transition', [$campaign, 'approve']) }}">@csrf<button class="primary">Approve campaign</button></form>@endif
        @if($campaign->status === 'approved')<form method="post" action="{{ route('admin.ads.transition', [$campaign, 'pause']) }}">@csrf<button>Pause</button></form>@endif
        @if($campaign->status === 'paused')<form method="post" action="{{ route('admin.ads.transition', [$campaign, 'resume']) }}">@csrf<button>Resume</button></form>@endif
        @if($canApprove && in_array($campaign->status, ['pending', 'approved', 'paused'], true))
            <form method="post" action="{{ route('admin.ads.transition', [$campaign, 'reject']) }}" class="filter">@csrf<input name="reason" maxlength="500" placeholder="Reason for rejecting" aria-label="Reason for rejecting"><button>Reject</button></form>
        @endif
        @if(! in_array($campaign->status, ['ended', 'rejected'], true))<form method="post" action="{{ route('admin.ads.transition', [$campaign, 'end']) }}">@csrf<button>End campaign</button></form>@endif
        <a href="{{ route('admin.ads.export', $campaign) }}">Download report (CSV)</a>
    </div>
</section>
@endif

<form method="post" action="{{ $campaign->exists ? route('admin.ads.update', $campaign) : route('admin.ads.store') }}" class="panel">
    @csrf @if($campaign->exists) @method('put') @endif
    <h2>Booking</h2>
    <div class="editor-grid">
        <div>
            <label>Advertiser<select name="advertiser_id" required><option value="">Choose</option>@foreach($advertisers as $a)<option value="{{ $a->id }}" @selected((int) old('advertiser_id', $campaign->advertiser_id) === $a->id)>{{ $a->name }}</option>@endforeach</select></label>
            <label>Campaign name<input name="name" maxlength="160" required value="{{ old('name', $campaign->name) }}"></label>
            <label>Starts (UTC, empty = when approved)<input type="datetime-local" name="starts_at" value="{{ old('starts_at', $campaign->starts_at?->format('Y-m-d\TH:i')) }}"></label>
            <label>Ends (UTC, empty = no end date)<input type="datetime-local" name="ends_at" value="{{ old('ends_at', $campaign->ends_at?->format('Y-m-d\TH:i')) }}"></label>
            <label>Pricing<select name="pricing">@foreach(\App\Models\AdCampaign::PRICING as $k => $label)<option value="{{ $k }}" @selected(old('pricing', $campaign->pricing) === $k)>{{ $label }}</option>@endforeach</select></label>
            <label>Rate (naira: per 1,000 impressions, per click, or the flat fee)<input type="number" name="rate_naira" min="0" step="0.01" required value="{{ old('rate_naira', $campaign->rate_kobo / 100) }}"></label>
            <label>Budget (naira, optional: stops delivery when reached)<input type="number" name="budget_naira" min="0" step="0.01" value="{{ old('budget_naira', $campaign->budget_kobo !== null ? $campaign->budget_kobo / 100 : '') }}"></label>
        </div>
        <div>
            <fieldset class="checks"><legend>Places on the site (none ticked = all)</legend>
                @foreach(\App\Models\AdPlacement::KEYS as $key => $label)<label class="check"><input type="checkbox" name="placements[]" value="{{ $key }}" @checked(in_array($key, old('placements', $campaign->placements ?? []), true))> {{ $label }} <span class="muted">({{ implode(', ', \App\Models\AdCreative::SLOT_SIZES[$key]) }})</span></label>@endforeach
            </fieldset>
            <fieldset class="checks"><legend>Only next to these sections (optional)</legend>
                @foreach($sections as $s)<label class="check"><input type="checkbox" name="section_ids[]" value="{{ $s->id }}" @checked(in_array($s->id, array_map('intval', old('section_ids', $campaign->section_ids ?? [])), true))> {{ $s->parent ? $s->parent->name.' › ' : '' }}{{ $s->name }}</label>@endforeach
            </fieldset>
            @if($tags->isNotEmpty())
            <fieldset class="checks"><legend>…or next to stories with these topics (optional)</legend>
                @foreach($tags as $t)<label class="check"><input type="checkbox" name="tag_ids[]" value="{{ $t->id }}" @checked(in_array($t->id, array_map('intval', old('tag_ids', $campaign->tag_ids ?? [])), true))> {{ $t->name }}</label>@endforeach
            </fieldset>
            @endif
            <label>Total impressions booked (optional cap)<input type="number" name="impression_cap" min="1" value="{{ old('impression_cap', $campaign->impression_cap) }}"></label>
            <label>Maximum per day (optional)<input type="number" name="daily_cap" min="1" value="{{ old('daily_cap', $campaign->daily_cap) }}"></label>
            <label>Maximum per reader per day (frequency cap, optional)<input type="number" name="frequency_cap" min="1" max="100" value="{{ old('frequency_cap', $campaign->frequency_cap) }}"></label>
            <label>Share of voice (weight 1–100 when several campaigns compete)<input type="number" name="weight" min="1" max="100" required value="{{ old('weight', $campaign->weight) }}"></label>
        </div>
    </div>
    @if($campaign->advertiser_notes)
        <div class="notice" role="note"><strong>Notes from the advertiser</strong> (sent in the portal; only they can change them)<br><span class="preserve">{{ $campaign->advertiser_notes }}</span></div>
    @endif
    <label>Internal notes (order number, contact, special terms; never shown to the advertiser)<textarea name="notes" rows="2" maxlength="3000">{{ old('notes', $campaign->notes) }}</textarea></label>
    <button class="primary">{{ $campaign->exists ? 'Save booking' : 'Create campaign' }}</button>
    @if($campaign->exists && $campaign->status === 'approved')<p class="muted">Changing dates, places or targeting of an approved campaign sends it back for approval.</p>@endif
</form>

@if($campaign->exists)
<section class="panel" aria-labelledby="camp-creatives">
    <h2 id="camp-creatives">Adverts</h2>
    @forelse($campaign->creatives as $creative)
        @php($cs = $byCreative[$creative->id] ?? null)
        <div class="ads-creative">
            @php($staged = $creative->media->status === \App\Models\Media::STAGING)
            @if($staged || $creative->media->isPublic())<img src="{{ $staged ? route('admin.ads.creatives.preview', $creative) : $creative->media->url(600) }}" alt="{{ $creative->media->alt }}" width="{{ min(300, \App\Models\AdCreative::dimensions($creative->size)[0]) }}" loading="lazy">@else<p class="muted">Image deleted when the advert was rejected.</p>@endif
            <div>
                <p><strong>{{ $creative->name }}</strong> · {{ \App\Models\AdCreative::SIZES[$creative->size] ?? $creative->size }} · <span class="pill">{{ ucfirst($creative->status) }}</span></p>
                <p class="muted">Links to {{ $creative->click_url }} · {{ number_format((int) ($cs->impressions ?? 0)) }} impressions · {{ number_format((int) ($cs->clicks ?? 0)) }} clicks</p>
                @if($creative->media->isNewsOnly())<p class="error">News only: not shown in adverts. Choose another picture.</p>@endif
                @if($creative->rejection_reason)<p class="muted">Rejected: {{ $creative->rejection_reason }}</p>@endif
                @if($canApprove && $creative->status !== 'approved' && ($staged || $creative->media->isPublic()))<form method="post" action="{{ route('admin.ads.creatives.decide', [$creative, 'approve']) }}">@csrf<button>Approve advert</button></form>@endif
                @if($canApprove && $creative->status !== 'rejected')<form method="post" action="{{ route('admin.ads.creatives.decide', [$creative, 'reject']) }}" class="filter">@csrf<input name="reason" maxlength="500" placeholder="Reason" aria-label="Reason for rejecting this advert"><button>Reject advert</button></form>@endif
            </div>
        </div>
    @empty
        <p>No adverts yet.</p>
    @endforelse
    <form method="post" action="{{ route('admin.ads.creatives.store', $campaign) }}">
        @csrf
        <h3>Add an advert</h3>
        <p class="muted">Upload the image to the <a href="{{ route('admin.media') }}">media library</a> first (it is scanned and approved there), in exactly the advert's shape.</p>
        <div class="editor-grid">
            <div>
                <label>Name<input name="name" maxlength="160" required value="{{ old('name') }}" placeholder="e.g. December offer, leaderboard"></label>
                <label>Format<select name="size">@foreach(\App\Models\AdCreative::SIZES as $k => $label)<option value="{{ $k }}" @selected(old('size') === $k)>{{ $label }}</option>@endforeach</select></label>
                <label>Link (https://)<input type="url" name="click_url" maxlength="2048" required value="{{ old('click_url') }}"></label>
            </div>
            <label>Image (approved, newest first)<select name="media_id" required size="8">@foreach($media as $m)<option value="{{ $m->id }}" @selected((int) old('media_id') === $m->id)>#{{ $m->id }} · {{ $m->width }} × {{ $m->height }} · {{ \Illuminate\Support\Str::limit($m->alt, 50) }}</option>@endforeach</select></label>
        </div>
        <button class="primary">Add advert</button>
    </form>
</section>

@if($daily->isNotEmpty())
<section class="panel" aria-labelledby="camp-daily">
    <h2 id="camp-daily">Delivery by day</h2>
    <div class="table-scroll"><table><thead><tr><th scope="col">Date (UTC)</th><th scope="col">Impressions</th><th scope="col">Clicks</th><th scope="col">CTR</th></tr></thead>
        <tbody>@foreach($daily as $d)<tr><td>{{ $d->day }}</td><td>{{ number_format($d->impressions) }}</td><td>{{ number_format($d->clicks) }}</td><td>{{ $d->impressions ? number_format(100 * $d->clicks / $d->impressions, 2).'%' : '—' }}</td></tr>@endforeach</tbody></table></div>
</section>
@endif
@endif
@endsection
