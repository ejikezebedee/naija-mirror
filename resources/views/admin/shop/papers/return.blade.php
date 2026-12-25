@extends('admin.shop.papers.layout')
@section('title', 'Return label')
@section('kind', 'label')
@section('paper')
<h1 class="screen-only">Return label</h1>
@if($sender)
<p class="from">From<br><span class="address">{{ $to }}</span></p>
<p class="to">To</p>
<p class="address big">{{ $sender }}</p>
<p class="small">Return of order {{ $order->number() }}, parcel {{ $parcel->number }}</p>
@else<p>Your own address is empty. Write it on the Delivery page of the shop first.</p>@endif
<p class="screen-only">This is only an address label. It pays no postage.</p>
@endsection
