@extends('layouts.admin')
@section('title', 'Points')
@section('content')
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop') }}">Shop</a></div><h1>Points</h1><p>Customers with an account collect points when they buy, and pay a part of a later order with them. Every number is yours. Nothing starts before you write how much to spend for one point.</p></div></div>
@include('admin.shop.marketing-links')
@if(\App\Services\Shop\Loyalty::open())<p class="notice">Open. {{ $customers }} {{ $customers === 1 ? 'customer has' : 'customers have' }} {{ number_format($left) }} points together.</p>
@else<div class="notice">Closed. Buyers see nothing about points.@unless(\App\Support\ShopSwitch::Points->isOn()) Points are also switched off on the Shop page.@endunless</div>@endif
<form class="panel" method="post" action="{{ route('admin.shop.points.update') }}">@csrf @method('PUT')
    <h2>Your rules</h2>
    <fieldset class="price-boxes"><legend>One point for every (empty = no points in that currency)</legend>@include('admin.shop.money-boxes', ['name' => 'every', 'at' => 'every', 'prices' => $rules['every']])</fieldset>
    <fieldset class="price-boxes"><legend>One point pays (empty = points pay nothing in that currency)</legend>@include('admin.shop.money-boxes', ['name' => 'worth', 'at' => 'worth', 'prices' => $rules['worth']])</fieldset>
    <p class="muted">Only the price of the products counts, after discounts and without delivery. After a refund the points of that order go back.</p>
    <div class="field-pair"><label>Fewest points to pay with (optional)<input type="number" name="least" min="1" inputmode="numeric" value="{{ old('least', $rules['least']) }}"></label>
    <label>Points end after this many months without any change (empty = never)<input type="number" name="months" min="1" max="120" inputmode="numeric" value="{{ old('months', $rules['months']) }}"></label></div>
    <h2>Invite a friend</h2>
    <p class="muted">A customer gets a link and a code for friends. Fill in one of these two, or both, to open it.</p>
    <label>Points for the one who invites, after the friend’s first paid order. They wait as many days as a commission on the Partners page<input type="number" name="friend_points" min="1" inputmode="numeric" value="{{ old('friend_points', $friends['points']) }}"></label>
    <label>What the friend gets<select name="friend_discount"><option value="">Nothing</option>@foreach($discounts as $id => $name)<option value="{{ $id }}" @selected((int) old('friend_discount', $friends['discount']) === $id)>{{ $name }}</option>@endforeach</select></label>
    <p class="muted">Only discounts with a code that are for a first order appear here. Make one on the <a href="{{ route('admin.shop.discounts') }}">Discounts page</a>.</p>
    <button class="primary">Save</button>
</form>
<form class="panel" method="post" action="{{ route('admin.shop.points.change') }}">@csrf
    <h2>Change one customer’s points</h2>
    <label>Their email address<input type="email" name="email" required maxlength="255" value="{{ old('email') }}"></label>
    <label>Points to add, or with a minus to take away<input type="number" name="points" required inputmode="numeric" value="{{ old('points') }}"></label>
    <label>Reason (the customer can read it)<input name="note" required maxlength="200" value="{{ old('note') }}"></label>
    <button>Change the points</button>
</form>
@endsection
