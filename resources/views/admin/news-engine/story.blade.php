@extends('layouts.admin')
@section('title', $story['package']['headline'] ?? $story['title'])
{{-- the text that waits for a yes comes first: for a change of a live story it is not the text on the site --}}
@php($package = $story['ask_package'] ?? $story['package'] ?? null)
@php($outlets = collect($package['sources'] ?? [])->pluck('outlet', 'id'))
@section('content')
<div class="admin-heading"><div><div class="kicker">Newsroom / {{ $engine->word('title') }}</div><h1>{{ $package['headline'] ?? $story['title'] }}</h1><p>{{ $package ? 'Finished.' : 'Not finished.' }} {{ $story['note'] ? \Illuminate\Support\Str::ucfirst($story['note']).'.' : '' }}</p></div><a class="primary" href="{{ $engine->to('index') }}">{{ $engine->word('back') }}</a></div>

@if($package && filled($story['ask'] ?? null) && (filled($story['ask_text'] ?? null) || ! in_array($story['site'] ?? null, ['live', 'review', 'withdrawn'], true)))
<section class="panel" id="ask" aria-labelledby="ask-title">
    <h2 id="ask-title">This story waits for your yes</h2>
    <p><strong>Why you are asked:</strong> {{ $story['ask'] }}</p>
    @include('admin.news-engine.change', ['change' => $story['ask_package']['change'] ?? null])
    @if(in_array(\App\Support\TransferMirror::SEALED, [$package['transfer_status'] ?? null, $package['format'] ?? null], true))
        <p><strong>Readers will be told that this transfer is officially confirmed.</strong></p>
    @endif
    @php($parts = ['the words', 'the facts', ...(isset($package['change']) ? [] : ['the address']), ...($asked ? ['the picture'] : [])])
    <p>Please read the story and its sources below first. It is published only if you say so. Your yes is for {{ \Illuminate\Support\Arr::join($parts, ', ', ' and ') }} on this page.@if($asked === null) {{ $engine->id === $engine::FOOTBALL ? 'No photo and no graphic goes out with this yes, only the cover this website draws from this headline, or none. If one comes later, you are asked again and see it here.'.(isset($package['change']) ? ' A photo that is on the story now stays.' : '') : 'The picture is not part of it and may still change.' }}@endif</p>
    @if($asked === false)<p class="notice-strong panel">The picture that belongs to this story cannot be shown here, so you cannot say yes yet.</p>@endif
    @include('admin.news-engine.wish', ['event' => $story['event'], 'wish' => $story['wish'] ?? null, 'name' => $package['headline'], 'may' => $asked === false ? ['no'] : ['send', 'no'], 'asked' => true, 'picture' => $asked ? \App\Services\Newsroom\TransferProof::pictureSeen($asked) : null, 'text' => $story['ask_text'] ?? null,
        'seen' => is_array($story['ask_package'] ?? null) ? \App\Services\Newsroom\TransferProof::seen($story['ask_package']) : null])
</section>
@endif

@if($package)
<section class="panel" id="text">
    <h2>The story</h2>
    @if($asked)
        <img class="engine-cover" src="{{ $asked->url(1200) }}" width="{{ $asked->width }}" height="{{ $asked->height }}" alt="{{ $asked->alt }}">
        <p class="muted">{{ $asked->caption }} {{ $asked->credit }}</p>
        <p class="muted">Read out to those who cannot see it: {{ $asked->alt }}</p>
    @elseif($asked === false)
    @elseif(($story['cover']['kind'] ?? null) === 'design')
        <img class="engine-cover" src="{{ $engine->to('cover', ['headline' => $package['headline'], 'desk' => $story['desk']]) }}" width="1600" height="900" alt="The drawn cover with the headline">
    @elseif(($story['cover']['kind'] ?? null) === 'photo')
        <p class="muted">Photo: {{ $story['cover']['caption'] }} {{ $story['cover']['credit'] }}, {{ $story['cover']['licence'] }}, Wikimedia Commons.</p>
    @elseif($graphic)
        <img class="engine-cover" src="{{ $graphic->url(1200) }}" width="{{ $graphic->width }}" height="{{ $graphic->height }}" alt="{{ $graphic->alt }}">
        <p class="muted">{{ $graphic->caption }} {{ $graphic->credit }}</p>
    @elseif(filled($story['cover']['kind'] ?? null))
        <p class="muted">A picture belongs to this story, but this page cannot show it.</p>
    @endif
    {{-- everything that belongs to the yes (TransferProof::seen) stands on this page --}}
    <dl class="snapshot">
        <dt>Section</dt><dd>{{ $package['section'] ?? '' }}</dd>
        <dt>Address</dt><dd>{{ isset($package['change']) ? 'The address of the story stays as it is.' : (filled($package['slug'] ?? null) ? route('article', \App\Support\ArticleSlug::normalise((string) $package['slug']) ?: '-') : 'Made by this website from the headline') }}</dd>
        <dt>Label readers see</dt><dd>{{ \App\Enums\ArticleKind::tryFrom((string) ($package['kind'] ?? ''))?->label() ?? $package['kind'] ?? 'Not said' }}</dd>
        @if($package['also_in'] ?? [])<dt>Also listed in</dt><dd>{{ implode(', ', (array) $package['also_in']) }}</dd>@endif
        @if($places = \App\Services\Newsroom\PackageRules::places($package))<dt>Places</dt><dd>{{ implode(', ', array_map(fn (string $place) => config('coverage.countries')[$place]['name'] ?? $place, $places)) }}</dd>@endif
    </dl>
    @if(isset(\App\Support\TransferMirror::FORMATS[$package['format'] ?? '']))
        <dl class="snapshot">
            <dt>Kind of football story</dt><dd>{{ \App\Support\TransferMirror::FORMATS[$package['format']][0] }}</dd>
            @if(isset(\App\Support\TransferMirror::STATUSES[$package['transfer_status'] ?? '']))<dt>The transfer</dt><dd>{{ \App\Support\TransferMirror::STATUSES[$package['transfer_status']][0] }}</dd>@endif
            @foreach(array_intersect_key(\App\Support\TransferMirror::DEAL, (array) ($package['deal'] ?? [])) as $fact => [$label])<dt>{{ $label }}</dt><dd>{{ $package['deal'][$fact] }}</dd>@endforeach
            @if(($package['deal']['free_agent'] ?? null) === true)<dt>From</dt><dd>No club: a free agent</dd>@endif
        </dl>
    @endif
    <p><strong>{{ $package['summary'] }}</strong></p>
    @php($whole = (string) preg_replace('/\r\n|\r/', "\n", (string) $package['body']))
    @php($told = \App\Services\Newsroom\TextChecks::withoutClosingLines($whole))
    @foreach(explode("\n\n", $told) as $para)<p>{{ $para }}</p>@endforeach
    @if(filled($closing = trim(substr($whole, strlen($told)))))<p class="muted">The text ends with: {{ $closing }}</p>@endif
</section>
<section class="panel" id="proof">
    <h2>How each sentence is proved</h2>
    <ul class="plain-list">@foreach($package['claims'] as $claim)<li>{{ $claim['text'] }} <span class="muted">{{ filter_var($claim['consequential'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 'Main point. ' : '' }}{{ filled($claim['attributed_to'] ?? null) ? 'Said by '.$claim['attributed_to'].'. ' : '' }}{{ collect($claim['source_ids'])->map(fn ($id) => $outlets[$id] ?? null)->filter()->unique()->implode(', ') }}</span></li>@endforeach</ul>
    @if($package['quotes'] ?? [])
        <h3>Quotations</h3>
        <ul class="plain-list">@foreach($package['quotes'] as $quote)<li>“{{ $quote['text'] ?? '' }}” <span class="muted">{{ implode(', ', array_filter([$quote['speaker'] ?? null, $outlets[$quote['source_id'] ?? ''] ?? $quote['source_id'] ?? null])) }}</span></li>@endforeach</ul>
    @endif
    <h3>Words from the outlets</h3>
    <ul class="plain-list">@foreach($package['sources'] as $s)<li><strong>{{ $s['outlet'] }}</strong> “{{ $s['excerpt'] }}”<br>{{ $s['title'] ?? '' }} <span class="muted">{{ implode(', ', array_filter([\App\Models\ArticleSource::TYPES[$s['type'] ?? 'media'] ?? $s['type'] ?? null, $s['published_at'] ?? null, filter_var($s['english'] ?? true, FILTER_VALIDATE_BOOLEAN) ? null : 'Not in English'])) }}</span><br>@if(preg_match('~^https?://~i', (string) $s['url']) === 1)<a href="{{ $s['url'] }}" target="_blank" rel="noopener noreferrer nofollow">{{ $s['url'] }}</a>@else{{ $s['url'] }}@endif</li>@endforeach</ul>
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
