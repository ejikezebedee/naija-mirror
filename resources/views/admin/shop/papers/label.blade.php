@extends('admin.shop.papers.layout')
@section('title', 'Address label')
@section('kind', 'label')
@section('paper')
<h1 class="screen-only">Address label</h1>
@if($sender)<p class="from">From<br><span class="address">{{ $sender }}</span></p>@else<p class="screen-only">Your own address is empty. Write it on the Delivery page of the shop, so an undeliverable parcel comes back to you.</p>@endif
<p class="to">To</p>
<p class="address big">{{ $to }}</p>
<p>Phone: {{ $order->delivery['phone'] }}</p>
<p class="small">Order {{ $order->number() }}, parcel {{ $parcel->number }}@if($parcel->weight_grams), {{ \App\Services\Shop\Shipping\Load::kilos($parcel->weight_grams) }} kg @endif @if($parcel->carrier_name)<br>{{ $parcel->carrier_name }} @endif {{ $parcel->tracking }}</p>
@endsection
