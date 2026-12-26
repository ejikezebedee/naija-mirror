@extends('layouts.admin')
@section('title', 'Times and ready answers')
@section('content')
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop.tickets') }}">Messages of buyers</a></div><h1>Times and ready answers</h1><p>Buyers see none of these numbers. They are for you and your colleagues.</p></div></div>
@include('admin.shop.care-links')
@if(in_array(null, $times, true))<div class="notice">Still empty: {{ collect(['the time for a first answer' => $times['first_hours'], 'the time until it is solved' => $times['solve_hours']])->filter(fn ($t) => $t === null)->keys()->join(' and ') }}. Without a time nobody is warned.</div>@endif
<form class="panel" method="post" action="{{ route('admin.shop.care') }}">@csrf @method('PUT')
    <h2>When is it too late?</h2>
    <p>When a buyer waits longer, the message moves up in the list and you get one email.</p>
    <label>Hours until the first answer<input name="first_hours" type="number" min="1" max="2000" value="{{ old('first_hours', $times['first_hours']) }}"></label>
    <label>Hours until it is solved<input name="solve_hours" type="number" min="1" max="2000" value="{{ old('solve_hours', $times['solve_hours']) }}"></label>
    <button class="primary">Save</button>
</form>
@foreach($ready as $one)
<details class="panel"><summary>{{ $one->title }}</summary>
<form method="post" action="{{ route('admin.shop.ready.update', $one) }}">@csrf @method('PUT')<label>Name<input name="title" required maxlength="100" value="{{ $one->title }}"></label><label>Answer<textarea name="body" rows="5" required maxlength="5000">{{ $one->body }}</textarea></label><button>Save</button></form>
<form method="post" action="{{ route('admin.shop.ready.destroy', $one) }}">@csrf @method('DELETE')<button>Delete<span class="sr"> {{ $one->title }}</span></button></form></details>
@endforeach
<form class="panel" method="post" action="{{ route('admin.shop.ready.store') }}">@csrf
    <h2>New ready answer</h2>
    <p>Your colleagues can start from it and change it before they send it.</p>
    <label>Name, only you see it<input name="title" required maxlength="100" value="{{ old('title') }}"></label>
    <label>Answer<textarea name="body" rows="5" required maxlength="5000">{{ old('body') }}</textarea></label>
    <button class="primary">Add</button>
</form>
@endsection
