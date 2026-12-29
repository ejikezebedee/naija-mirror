@extends('layouts.admin')
@section('title', $engine->word('title'))
@php($ago = fn ($at) => $at ? \Illuminate\Support\Carbon::createFromTimestamp((int) $at)->diffForHumans() : 'never')
@section('content')
<div class="admin-heading"><div><div class="kicker">Newsroom / {{ $engine->word('title') }}</div><h1>{{ $engine->word('title') }}</h1><p>{{ $engine->word('about') }}</p>
    @if($other = $engine->other())<p>{{ $other->id === $other::FOOTBALL ? 'Football has a page of its own' : 'All other news has a page of its own' }}: <a class="link-button" href="{{ $other->to('index') }}">{{ $other->word('title') }}</a>.</p>@endif</div>
    @if($state)<a class="primary" href="{{ $engine->to('sources') }}">{{ $engine->word('sources') }}</a>@endif</div>

@if($missing)
    <p class="notice-strong panel">The football engine is only half set up on the server. Missing: {{ implode(', ', $missing) }}.{{ $engine::apart() ? '' : ' Until then this website cannot tell its keys, so it cannot hold back a football story by itself.' }}</p>
@endif
@if($state === null)
    <section class="panel"><h2>No connection</h2><p>{{ $trouble }}</p><p class="muted">Your website and its published stories are not affected.</p></section>
    @includeWhen($ask !== null, 'admin.news-engine.ask-switch')
@else
@php($desk = collect($state['desks'])->pluck('name', 'id'))
{{-- Finished stories the engine may publish only after a yes. An engine that sends no `ask` has none. --}}
@php($asks = collect($state['chosen'])->filter(fn ($s) => filled($s['ask'] ?? null) && ($s['headline'] ?? null) && $s['state'] !== 'failed' && (filled($s['ask_text'] ?? null) || ! in_array($s['site'] ?? null, ['live', 'review', 'withdrawn'], true))))
@if($asks->isNotEmpty())
<section class="panel" id="ask" aria-labelledby="ask-title">
    <h2 id="ask-title">Waiting for your yes</h2>
    <p class="muted">These stories are finished and checked, but they are published only if you say so. Without an answer they are dropped after two days.</p>
    @foreach($asks as $s)
        <article class="engine-ask">
            <h3>{{ $s['headline'] }}</h3>
            <p><strong>Why you are asked:</strong> {{ $s['ask'] }}</p>
            @include('admin.news-engine.change', ['change' => $s['ask_package']['change'] ?? null])
            <p class="muted">{{ $desk[$s['desk']] ?? \Illuminate\Support\Str::ucfirst($s['desk']) }}, finished {{ $ago($s['at'] ?? $s['chosen_at']) }}. You say yes on its own page, where the whole story stands.</p>
            <p><a class="primary" href="{{ $engine->to('story', $s['event']) }}">{{ $s['wish'] ? 'Read the whole story' : 'Read and decide' }}<span class="sr-only">: {{ $s['headline'] }}</span></a></p>
            @include('admin.news-engine.wish', ['event' => $s['event'], 'wish' => $s['wish'], 'name' => $s['headline'], 'may' => ['no'], 'asked' => true])
        </article>
    @endforeach
</section>
@endif
<section class="panel" id="status">
    <h2>Now</h2>
    @if($state['problems'])
        <ul class="checks">@foreach($state['problems'] as $problem)<li class="check-error">{{ $problem['text'] }}</li>@endforeach</ul>
    @else
        <ul class="checks"><li class="check-ok">Everything works.</li></ul>
    @endif
    <dl class="snapshot">
        <dt>Last look at the news</dt><dd>{{ $ago($state['last_turn']) }}</dd>
        <dt>News sources</dt><dd>{{ number_format($state['sources']['answering']) }} of {{ number_format($state['sources']['all']) }} answer{{ $state['sources']['off'] ? ', '.$state['sources']['off'].' switched off by you' : '' }}</dd>
        <dt>Reports in 24 hours</dt><dd>{{ number_format($state['reports_day'] ?? 0) }}</dd>
        <dt>AI today</dt><dd>asked {{ number_format($state['ai']['asked']) }} times, {{ number_format($state['ai']['answered']) }} good answers</dd>
        <dt>Publishing</dt><dd>{{ ($state['settings']['publish'] ?? false) ? 'Publishing is on'.(($state['site']['note'] ?? null) ? ': '.$state['site']['note'] : '') : 'Publishing is off: finished stories stay here' }}</dd>
        <dt>Last backup</dt><dd>{{ ($state['backup'] ?? null) ? $ago($state['backup']['at']).($state['backup']['ok'] ? '' : ' (failed)') : 'none yet' }}</dd>
    </dl>
</section>

@includeWhen($ask !== null, 'admin.news-engine.ask-switch')

@if($engine->withoutFootball() && ($state['settings']['football'] ?? null) === true)
<section class="panel" id="football" aria-labelledby="football-title">
    <h2 id="football-title">Football is on here too</h2>
    <p>The {{ $engine->word('title') }} still writes football stories too, although football has an engine of its own.</p>
    <form method="post" action="{{ $engine->to('settings') }}">@csrf @method('PUT')<input type="hidden" name="football" value="0"><button class="primary">Switch football off here</button></form>
</section>
@endif

<form method="post" action="{{ $engine->to('settings') }}">
    @csrf @method('PUT')
    <fieldset class="panel" id="settings">
        <legend>Switches</legend>
        @foreach(['collect' => 'Collect news', 'write' => 'Write stories', 'photos' => 'Look for free photos', 'drawn' => 'Draw our own cover when there is no photo', 'publish' => 'Publish finished stories on the site by itself', 'follow' => 'Update and correct stories that are on the site', 'football' => 'Football for Transfer Mirror'] as $name => $label)
            @continue((in_array($name, ['follow', 'football'], true) && ! isset($state['settings'][$name])) || ($name === 'football' && $engine->withoutFootball()))
            <input type="hidden" name="{{ $name }}" value="0">
            <label class="check"><input type="checkbox" name="{{ $name }}" value="1" @checked((bool) old($name, $state['settings'][$name] ?? false))> {{ $label }}</label>
        @endforeach
        <label>Stories a day, at most<input type="number" name="day" min="1" max="100" required value="{{ old('day', $state['settings']['day']) }}"></label>
        <div class="table-scroll" tabindex="0" role="region" aria-label="Desks"><table>
            <thead><tr><th scope="col">Desk</th><th scope="col">On</th><th scope="col">Usual number a day</th><th scope="col">At most a day</th><th scope="col">Last 24 hours</th></tr></thead>
            <tbody>
            @foreach($state['desks'] as $d)
                @continue($d['id'] === 'ask-all')
                <tr>
                    <th scope="row">{{ $d['name'] }}</th>
                    <td><input type="hidden" name="desks[{{ $d['id'] }}][on]" value="0"><input type="checkbox" name="desks[{{ $d['id'] }}][on]" value="1" aria-label="{{ $d['name'] }} on" @checked((bool) old('desks.'.$d['id'].'.on', $d['on']))></td>
                    <td><input type="number" name="desks[{{ $d['id'] }}][aim]" min="1" max="100" required aria-label="{{ $d['name'] }}, usual number a day" value="{{ old('desks.'.$d['id'].'.aim', $d['aim']) }}"></td>
                    <td><input type="number" name="desks[{{ $d['id'] }}][most]" min="0" max="100" required aria-label="{{ $d['name'] }}, at most a day" value="{{ old('desks.'.$d['id'].'.most', $d['most']) }}"></td>
                    <td>{{ $d['chosen'] }} chosen, {{ $d['finished'] }} finished</td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
        <button class="primary">Save</button>
    </fieldset>
</form>

<section class="panel table-scroll" id="stories" tabindex="0" role="region" aria-labelledby="stories-title">
    <h2 id="stories-title">Chosen stories, last 3 days</h2>
    <table>
        <thead><tr><th scope="col">Story</th><th scope="col">Desk</th><th scope="col">State</th><th scope="col">Your decision</th></tr></thead>
        <tbody>
        @forelse($state['chosen'] as $s)
            <tr>
                <td><a href="{{ $engine->to('story', $s['event']) }}">{{ $s['headline'] ?? $s['title'] }}</a>@if($s['breaking']) <span class="pill">Breaking</span>@endif</td>
                <td>{{ $desk[$s['desk']] ?? $s['desk'] }}</td>
                <td>{{ $s['says'] }}, {{ $ago($s['at'] ?? $s['chosen_at']) }}@if($s['note'])<br><span class="muted">{{ $s['note'] }}</span>@endif
                    @if($s['site'] ?? null)<br>@if($s['site'] === 'live' && preg_match('~^https?://~i', (string) ($s['url'] ?? '')) === 1)<a href="{{ $s['url'] }}">On the site</a>@if($s['changes'] ?? 0)<span class="muted">, changed {{ $s['changes'] === 1 ? 'once' : $s['changes'].' times' }}</span>@endif @else<span class="muted">{{ ['live' => 'On the site', 'refused' => 'Not taken by the site', 'passed' => 'The site would take it', 'withdrawn' => 'Taken back from the site', 'review' => 'Waits for an editor on the site', 'stuck' => 'Please look on the site'][$s['site']] ?? 'On its way to the site' }}{{ ($s['site_note'] ?? null) ? ': '.$s['site_note'] : '' }}</span>@endif @endif</td>
                <td>@if($asks->contains('event', $s['event']))<a href="#ask">Waits for your yes, above</a>@else @include('admin.news-engine.wish', ['event' => $s['event'], 'wish' => $s['wish'], 'name' => $s['headline'] ?? $s['title'], 'may' => in_array($s['site'] ?? null, ['live', 'review'], true) ? [] : array_filter([in_array($s['state'], ['done', 'failed'], true) && $s['chosen_at'] > $state['now'] - 82800 ? 'again' : null, $s['state'] === 'failed' ? null : 'no'])])@endif</td>
            </tr>
        @empty
            <tr><td colspan="4">No story was chosen in the last 3 days.</td></tr>
        @endforelse
        </tbody>
    </table>
</section>

@foreach(['next' => ['Next in line', 'Good stories that wait for a place.'], 'wait' => ['Waiting for a second outlet', 'Only one outlet reported these so far.']] as $line => [$title, $text])
<section class="panel table-scroll" id="{{ $line }}" tabindex="0" role="region" aria-labelledby="{{ $line }}-title">
    <h2 id="{{ $line }}-title">{{ $title }}</h2>
    <p class="muted">{{ $text }} {{ number_format($state['waiting'][$line] ?? 0) }} in all; the first {{ count($state[$line]) }} are shown.</p>
    <table>
        <thead><tr><th scope="col">Story</th><th scope="col">Desk</th><th scope="col">Points</th><th scope="col">Outlets</th><th scope="col">Your decision</th></tr></thead>
        <tbody>
        @forelse($state[$line] as $s)
            <tr>
                <td><a href="{{ $engine->to('story', $s['event']) }}">{{ $s['title'] }}</a><br><span class="muted">first report {{ $ago($s['first']) }}</span></td>
                <td>{{ $desk[$s['desk']] ?? $s['desk'] }}</td><td>{{ $s['points'] }}</td><td>{{ $s['outlets'] }}</td>
                <td>@include('admin.news-engine.wish', ['event' => $s['event'], 'wish' => $s['wish'], 'name' => $s['title'], 'may' => ['yes', 'no']])</td>
            </tr>
        @empty
            <tr><td colspan="5">Nothing waits here.</td></tr>
        @endforelse
        </tbody>
    </table>
</section>
@endforeach
@endif
@endsection
