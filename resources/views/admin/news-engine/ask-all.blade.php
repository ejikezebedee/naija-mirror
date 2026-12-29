@extends('layouts.admin')
@section('title', 'Stop asking before every football story?')
@section('content')
<div class="admin-heading"><div><div class="kicker">Newsroom / {{ $engine->word('title') }}</div><h1>Stop asking before every football story?</h1></div><a class="primary" href="{{ $engine->to('index') }}">{{ $engine->word('back') }}</a></div>
<section class="panel" aria-labelledby="then-title">
    <h2 id="then-title">What changes</h2>
    <p>Now the {{ mb_strtolower($engine->word('title')) }} asks you before {{ $engine->id === $engine::FOOTBALL ? 'every story for Transfer Mirror' : 'every football story' }}. If you switch this off, these go out by themselves, and you are not asked:</p>
    <ul>
        <li>ordinary football news, such as results, matches and injuries</li>
        <li>transfers that the club or the league has confirmed, or that two separate outlets report as confirmed</li>
    </ul>
    <p>A transfer that is not finished or not proved still waits for your yes when its status, the headline or the summary tells of it. A mention that stands only further down in the story may go out without it.</p>
    <p>{{ $engine->id === $engine::FOOTBALL ? 'Football that the live newsroom publishes under Sport has never waited for your yes, and this switch does not change that.' : 'This is about football in every section, also under Sport.' }}</p>
    @unless($publishes)<p>Publishing is off at the moment, so nothing goes out until you switch that on too.</p>@endunless
    <form method="post" action="{{ $engine->to('ask-all') }}">
        @csrf @method('PUT')
        <input type="hidden" name="on" value="0"><input type="hidden" name="sure" value="1">
        <button>Yes, stop asking me</button>
    </form>
    <p><a class="primary" href="{{ $engine->to('index') }}">No, keep asking me</a></p>
</section>
@endsection
