@extends('layouts.admin')
@section('title', $story['package']['headline'] ?? $story['title'])
@php($package = $story['package'] ?? null)
@php($outlets = collect($package['sources'] ?? [])->pluck('outlet', 'id'))
@section('content')
<div class="admin-heading"><div><div class="kicker">Newsroom / News engine</div><h1>{{ $package['headline'] ?? $story['title'] }}</h1><p>{{ $package ? 'Finished.' : 'Not finished.' }} {{ $story['note'] ? \Illuminate\Support\Str::ucfirst($story['note']).'.' : '' }}</p></div><a class="primary" href="{{ route('admin.news-engine.index') }}">Back to the engine</a></div>

@if($package)
<section class="panel" id="text">
    <h2>The story</h2>
    @if(($story['cover']['kind'] ?? null) === 'design')
        <img class="engine-cover" src="{{ route('admin.news-engine.cover', ['headline' => $package['headline'], 'desk' => $story['desk']]) }}" width="1600" height="900" alt="The drawn cover with the headline">
    @elseif(($story['cover']['kind'] ?? null) === 'photo')
        <p class="muted">Photo: {{ $story['cover']['caption'] }} {{ $story['cover']['credit'] }}, {{ $story['cover']['licence'] }}, Wikimedia Commons.</p>
    @endif
    <p><strong>{{ $package['summary'] }}</strong></p>
    {{-- the last line of the text is its list of links; the outlets stand below --}}
    @foreach(explode("\n\n", $package['body']) as $para)@unless(str_starts_with($para, 'Sources: ['))<p>{{ $para }}</p>@endunless @endforeach
</section>
<section class="panel" id="proof">
    <h2>How each sentence is proved</h2>
    <ul class="plain-list">@foreach($package['claims'] as $claim)<li>{{ $claim['text'] }} <span class="muted">{{ collect($claim['source_ids'])->map(fn ($id) => $outlets[$id] ?? null)->filter()->unique()->implode(', ') }}</span></li>@endforeach</ul>
    <h3>Words from the outlets</h3>
    <ul class="plain-list">@foreach($package['sources'] as $s)<li><strong>{{ $s['outlet'] }}</strong> “{{ $s['excerpt'] }}”</li>@endforeach</ul>
</section>
@endif
@if($story['problems'] || $story['removed'])
<section class="panel" id="faults">
    <h2>What the checks found</h2>
    <ul class="checks">
        @foreach($package ? [] : $story['problems'] as $why)<li class="check-error">{{ $why }}</li>@endforeach
        @foreach($story['removed'] as $why)<li class="check-warn">Taken out: {{ $why }}</li>@endforeach
    </ul>
</section>
@endif
@if($story['changes'] ?? [])
<section class="panel" id="changes">
    <h2>Updates and corrections</h2>
    <ul class="plain-list">@foreach($story['changes'] as $c)<li><strong>{{ $c['kind'] === 'correction' ? 'Correction' : 'Update' }}</strong> {{ $c['says'] }}, {{ \Illuminate\Support\Carbon::createFromTimestamp((int) $c['at'])->diffForHumans() }}@if($c['text'])<br>{{ $c['text'] }}@endif @if($c['note'])<br><span class="muted">{{ $c['note'] }}</span>@endif</li>@endforeach</ul>
</section>
@endif
<section class="panel" id="why">
    <h2>Why it was chosen: {{ $story['points'] }} points</h2>
    <ul class="plain-list">@foreach($story['why'] as [$reason, $points])<li>{{ $points > 0 ? '+' : '' }}{{ $points }} {{ $reason }}</li>@endforeach</ul>
    <h3>Who reported it</h3>
    <ul class="plain-list">@foreach($story['reports'] as $r)<li><strong>{{ $r['outlet'] }}</strong> @if(preg_match('~^https?://~i', (string) $r['url']) === 1)<a href="{{ $r['url'] }}" target="_blank" rel="noopener noreferrer nofollow">{{ $r['title'] }}</a>@else{{ $r['title'] }}@endif</li>@endforeach</ul>
    @if($story['writer'] ?? null)<p class="muted">Written by {{ $story['writer'] }}, checked by {{ $story['checker'] ?? 'nobody yet' }}, {{ $story['repairs'] }} {{ $story['repairs'] === 1 ? 'repair' : 'repairs' }}.</p>@endif
</section>
@endsection
