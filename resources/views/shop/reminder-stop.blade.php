@extends('layouts.minimal')
@section('title', 'Reminder of your cart')
@section('content')
<h1>Reminder of your cart</h1>
@if($done)
    <p>Done. You get no more reminders of your cart.</p>
@else
    <p>Do you want no more emails about what is in your cart?</p>
    <form method="post" action="{{ $action }}">@csrf<button class="primary">Stop these emails</button></form>
@endif
@endsection
