@extends('layouts.public')
@section('title', 'Contact the newsroom | '.config('app.name'))
@section('description', 'How to reach the editors of The Naija Mirror, request a correction or send a tip.')
@section('content')
<article class="article-page">
    <h1>Contact the newsroom</h1>
    @php($listed = array_filter($contacts))
    @if($listed)
        <dl class="contact-list">
            @foreach($listed as $label => $value)
                <dt>{{ $label }}</dt>
                <dd>@if(filter_var($value, FILTER_VALIDATE_EMAIL))<a href="mailto:{{ $value }}">{{ $value }}</a>@else{{ $value }}@endif</dd>
            @endforeach
        </dl>
    @else
        <div class="notice" role="note">Verified editorial contact details will be published here before launch.</div>
    @endif
    @if($publisher['name'])
        <h2>Publisher</h2>
        <p>{{ $publisher['name'] }}@if($publisher['registration']) · {{ $publisher['registration'] }}@endif</p>
        @if($publisher['address'])<p class="preserve">{{ $publisher['address'] }}</p>@endif
    @endif
    <p class="muted">To report an error in our journalism, see our <a href="{{ route('corrections') }}">corrections policy</a>.</p>
</article>
@endsection
