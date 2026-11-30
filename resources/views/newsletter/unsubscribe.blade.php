@extends('layouts.minimal')
@section('title', 'Unsubscribe')
@section('content')
<h1>Unsubscribe</h1>
@if($subscriber->status === 'unsubscribed')
    <p>This address is already unsubscribed.</p>
@else
    <p>Stop sending The Mirror briefing to this address?</p>
    <form method="post" action="{{ $action }}">@csrf<button class="primary">Unsubscribe</button></form>
@endif
@endsection
