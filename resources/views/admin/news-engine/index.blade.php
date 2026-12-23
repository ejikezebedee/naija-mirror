@extends('layouts.admin')
@section('title', 'News engine')
@php($ago = fn ($at) => $at ? \Illuminate\Support\Carbon::createFromTimestamp((int) $at)->diffForHumans() : 'never')
@section('content')
<div class="admin-heading"><div><div class="kicker">Newsroom / News engine</div><h1>News engine</h1><p>It reads the news sources, chooses stories, writes them and checks them. You decide here what it does.</p></div>
    @if($state)<a class="primary" href="{{ route('admin.news-engine.sources') }}">News sources</a>@endif</div>

@if($state === null)
    <section class="panel"><h2>No connection</h2><p>{{ $trouble }}</p><p class="muted">Your website and its published stories are not affected.</p></section>
@else
@php($desk = collect($state['desks'])->pluck('name', 'id'))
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
        <dt>Free AI today</dt><dd>asked {{ number_format($state['ai']['asked']) }} times, {{ number_format($state['ai']['answered']) }} good answers</dd>
        <dt>Publishing</dt><dd>{{ ($state['settings']['publish'] ?? false) ? 'Publishing is on'.(($state['site']['note'] ?? null) ? ': '.$state['site']['note'] : '') : 'Publishing is off: finished stories stay here' }}</dd>
        <dt>Last backup</dt><dd>{{ ($state['backup'] ?? null) ? $ago($state['backup']['at']).($state['backup']['ok'] ? '' : ' (failed)') : 'none yet' }}</dd>
    </dl>
</section>

<form method="post" action="{{ route('admin.news-engine.settings') }}">
    @csrf @method('PUT')
    <fieldset class="panel" id="settings">
        <legend>Switches</legend>
        @foreach(['collect' => 'Collect news', 'write' => 'Write stories', 'photos' => 'Look for free photos', 'drawn' => 'Draw our own cover when there is no photo', 'publish' => 'Publish finished stories on the site by itself', 'follow' => 'Update and correct stories that are on the site'] as $name => $label)
            @continue($name === 'follow' && ! isset($state['settings']['follow']))
            <input type="hidden" name="{{ $name }}" value="0">
            <label class="check"><input type="checkbox" name="{{ $name }}" value="1" @checked((bool) old($name, $state['settings'][$name] ?? false))> {{ $label }}</label>
        @endforeach
        <label>Stories a day, at most<input type="number" name="day" min="1" max="100" required value="{{ old('day', $state['settings']['day']) }}"></label>
        <div class="table-scroll" tabindex="0" role="region" aria-label="Desks"><table>
            <thead><tr><th scope="col">Desk</th><th scope="col">On</th><th scope="col">Usual number a day</th><th scope="col">At most a day</th><th scope="col">Last 24 hours</th></tr></thead>
            <tbody>
            @foreach($state['desks'] as $d)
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
                <td><a href="{{ route('admin.news-engine.story', $s['event']) }}">{{ $s['headline'] ?? $s['title'] }}</a>@if($s['breaking']) <span class="pill">Breaking</span>@endif</td>
                <td>{{ $desk[$s['desk']] ?? $s['desk'] }}</td>
                <td>{{ $s['says'] }}, {{ $ago($s['at'] ?? $s['chosen_at']) }}@if($s['note'])<br><span class="muted">{{ $s['note'] }}</span>@endif
                    @if($s['site'] ?? null)<br>@if($s['site'] === 'live' && preg_match('~^https?://~i', (string) ($s['url'] ?? '')) === 1)<a href="{{ $s['url'] }}">On the site</a>@if($s['changes'] ?? 0)<span class="muted">, changed {{ $s['changes'] === 1 ? 'once' : $s['changes'].' times' }}</span>@endif @else<span class="muted">{{ ['live' => 'On the site', 'refused' => 'Not taken by the site', 'passed' => 'The site would take it', 'withdrawn' => 'Taken back from the site', 'review' => 'Waits for an editor on the site', 'stuck' => 'Please look on the site'][$s['site']] ?? 'On its way to the site' }}{{ ($s['site_note'] ?? null) ? ': '.$s['site_note'] : '' }}</span>@endif @endif</td>
                <td>@include('admin.news-engine.wish', ['event' => $s['event'], 'wish' => $s['wish'], 'name' => $s['headline'] ?? $s['title'], 'may' => in_array($s['site'] ?? null, ['live', 'review'], true) ? [] : array_filter([in_array($s['state'], ['done', 'failed'], true) && $s['chosen_at'] > $state['now'] - 82800 ? 'again' : null, $s['state'] === 'failed' ? null : 'no'])])</td>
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
                <td><a href="{{ route('admin.news-engine.story', $s['event']) }}">{{ $s['title'] }}</a><br><span class="muted">first report {{ $ago($s['first']) }}</span></td>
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
