@extends('layouts.admin')
@section('title', 'News sources')
@section('content')
<div class="admin-heading"><div><div class="kicker">Newsroom / News engine</div><h1>News sources</h1><p>Sources with a problem come first. The engine tries them again by itself.</p></div><a class="primary" href="{{ route('admin.news-engine.index') }}">Back to the engine</a></div>
@if($trouble)
    <section class="panel"><h2>No connection</h2><p>{{ $trouble }}</p></section>
@else
<section class="panel table-scroll" tabindex="0" role="region" aria-label="News sources">
    <table>
        <thead><tr><th scope="col">Source</th><th scope="col">Place</th><th scope="col">State</th><th scope="col">Reports, 24 hours</th><th scope="col">Reading</th></tr></thead>
        <tbody>
        @foreach($sources as $s)
            <tr>
                <th scope="row">{{ $s['name'] }}</th>
                <td>{{ \Illuminate\Support\Str::headline((string) $s['place']) }}</td>
                <td>{{ $s['on'] ? $s['says'] : 'Switched off by you' }}</td>
                <td>{{ $s['reports'] }}</td>
                <td><form method="post" action="{{ route('admin.news-engine.source') }}">@csrf<input type="hidden" name="id" value="{{ $s['id'] }}"><input type="hidden" name="on" value="{{ $s['on'] ? 0 : 1 }}"><button>{{ $s['on'] ? 'Switch off' : 'Switch on' }}<span class="sr-only">: {{ $s['name'] }}</span></button></form></td>
            </tr>
        @endforeach
        </tbody>
    </table>
</section>
@endif
@endsection
