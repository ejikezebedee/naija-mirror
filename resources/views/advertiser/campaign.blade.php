@extends('layouts.advertiser')
@section('title', $campaign->name)
@section('content')
@php($money = fn ($kobo) => \App\Models\AdInvoice::money((int) $kobo))
<div class="admin-heading">
    <div><div class="kicker">Advertiser portal / Campaigns</div><h1>{{ $campaign->name }}</h1>
        <p><span class="pill">{{ $campaign->statusLabel() }}</span>
            @if($campaign->rejection_reason && $campaign->status === 'rejected')<br><strong>Not approved:</strong> {{ $campaign->rejection_reason }} You can change the campaign and send it again.@endif
            @if($campaign->status === 'pending')<br>Waiting for our advertising team to check it.@endif</p></div>
    <a href="{{ route('advertiser.dashboard') }}">← Your campaigns</a>
</div>

<section class="panel" aria-labelledby="camp-figures">
    <h2 id="camp-figures">Performance</h2>
    <div class="metrics">
        <div class="metric"><span class="kicker">Impressions (on screen)</span><strong>{{ number_format($report['impressions']) }}</strong></div>
        <div class="metric"><span class="kicker">Clicks</span><strong>{{ number_format($report['clicks']) }}</strong><small>{{ $report['ctr'] !== null ? number_format($report['ctr'], 2).'% click-through' : '' }}</small></div>
        <div class="metric"><span class="kicker">Cost so far</span><strong>{{ $campaign->rate_kobo > 0 ? $money($report['earned_kobo']) : 'Price to be agreed' }}</strong>
            <small>@if($campaign->rate_kobo > 0){{ \App\Models\AdCampaign::PRICING[$campaign->pricing] }}: {{ $money($campaign->rate_kobo) }}@endif @if($report['budget_left_kobo'] !== null) · {{ $money($report['budget_left_kobo']) }} of {{ $money($campaign->budget_kobo) }} budget left @endif</small></div>
    </div>
    <p class="muted">An impression is counted when at least half of the advert has been on a reader's screen for a second. Robots, repeated views beyond a daily limit and clicks without a view are not counted. Figures are totals only: we keep nothing about individual readers.</p>
    <div class="filter">
        @if(in_array($campaign->status, ['draft', 'rejected'], true))<form method="post" action="{{ route('advertiser.campaigns.transition', [$campaign->id, 'submit']) }}">@csrf<button class="primary">Send for approval</button></form>@endif
        @if($campaign->status === 'pending')<form method="post" action="{{ route('advertiser.campaigns.transition', [$campaign->id, 'withdraw']) }}">@csrf<button>Withdraw from approval</button></form>@endif
        @if($campaign->status === 'approved')<form method="post" action="{{ route('advertiser.campaigns.transition', [$campaign->id, 'pause']) }}">@csrf<button>Pause</button></form>@endif
        @if($campaign->status === 'paused')<form method="post" action="{{ route('advertiser.campaigns.transition', [$campaign->id, 'resume']) }}">@csrf<button>Resume</button></form>@endif
        @if($campaign->status !== 'ended')<form method="post" action="{{ route('advertiser.campaigns.transition', [$campaign->id, 'end']) }}">@csrf<button>End campaign</button></form>@endif
        <a href="{{ route('advertiser.campaigns.export', $campaign->id) }}">Download report (CSV)</a>
    </div>
</section>

<section class="panel" aria-labelledby="camp-adverts">
    <h2 id="camp-adverts">Adverts</h2>
    @forelse($campaign->creatives as $creative)
        @php($cs = $report['byCreative'][$creative->id] ?? null)
        <div class="ads-creative">
            @if($creative->media->isPublic())<img src="{{ $creative->media->url(600) }}" alt="{{ $creative->media->alt }}" width="{{ min(300, \App\Models\AdCreative::dimensions($creative->size)[0]) }}" loading="lazy">@endif
            <div>
                <p><strong>{{ $creative->name }}</strong> · {{ $sizes[$creative->size] ?? $creative->size }} · <span class="pill">{{ ['pending' => 'Waiting for approval', 'approved' => 'Approved', 'rejected' => 'Not approved'][$creative->status] ?? $creative->status }}</span></p>
                <p class="muted">Links to {{ $creative->click_url }} · {{ number_format((int) ($cs->impressions ?? 0)) }} impressions · {{ number_format((int) ($cs->clicks ?? 0)) }} clicks</p>
                @if($creative->rejection_reason)<p class="muted">Reason: {{ $creative->rejection_reason }}</p>@endif
                @if($creative->status !== 'approved')<form method="post" action="{{ route('advertiser.creatives.destroy', $creative->id) }}">@csrf @method('delete')<button>Remove advert</button></form>@endif
            </div>
        </div>
    @empty
        <p>No adverts yet. Upload at least one before sending the campaign for approval.</p>
    @endforelse

    @if($campaign->status !== 'ended')
    <form method="post" action="{{ route('advertiser.creatives.store', $campaign->id) }}" enctype="multipart/form-data">
        @csrf
        <h3>Upload an advert</h3>
        <p class="muted">JPEG, PNG or WebP, up to 5 MB, in exactly the shape of the format. For sharp screens upload it at twice the size (for example 600 × 500 for a 300 × 250 rectangle); the image must be at least 320 pixels wide. Hidden data in the file (camera details, location) is removed.</p>
        <div class="editor-grid">
            <div>
                <label>Name (for your records)<input name="name" maxlength="160" required value="{{ old('name') }}"></label>
                <label>Format<select name="size">@foreach($sizes as $k => $label)<option value="{{ $k }}" @selected(old('size') === $k)>{{ $label }}</option>@endforeach</select></label>
                <label>Link (https://)<input type="url" name="click_url" maxlength="2048" required value="{{ old('click_url') }}"></label>
            </div>
            <div>
                <label>Image<input type="file" name="file" accept="image/jpeg,image/png,image/webp" required></label>
                <label>Description for readers who cannot see images<input name="alt" maxlength="300" required value="{{ old('alt') }}"></label>
            </div>
        </div>
        <button class="primary">Upload advert</button>
    </form>
    @endif
</section>

<form method="post" action="{{ route('advertiser.campaigns.update', $campaign->id) }}" class="panel">
    @csrf @method('put')
    <h2>Booking</h2>
    @unless($editable)<p class="muted">The booking can be changed only while the campaign is a draft or was not approved. To change a running campaign, end it and book a new one, or contact our advertising team.</p>@endunless
    @include('advertiser.partials.campaign-fields')
    @if($editable)<button class="primary">Save booking</button>@endif
</form>

@if($report['daily']->isNotEmpty())
<section class="panel" aria-labelledby="camp-daily">
    <h2 id="camp-daily">Delivery by day</h2>
    <div class="table-scroll"><table><thead><tr><th scope="col">Date (UTC)</th><th scope="col">Impressions</th><th scope="col">Clicks</th><th scope="col">Click-through</th></tr></thead>
        <tbody>@foreach($report['daily'] as $d)<tr><td>{{ $d->day }}</td><td>{{ number_format($d->impressions) }}</td><td>{{ number_format($d->clicks) }}</td><td>{{ $d->impressions ? number_format(100 * $d->clicks / $d->impressions, 2).'%' : '—' }}</td></tr>@endforeach</tbody></table></div>
</section>
@endif
@endsection
