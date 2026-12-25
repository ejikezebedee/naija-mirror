@extends('admin.shop.papers.layout')
@section('title', 'Customs paper')
@section('paper')
@php([$money, $load] = [\App\Support\Money::class, \App\Services\Shop\Shipping\Load::class])
<h1>What is in this parcel</h1>
<p class="screen-only">Use it to fill in the customs form of your carrier. It is not an official customs form. It holds only what you entered for each product.</p>
<div class="two"><p>From<br><span class="address">{{ $sender }}</span></p><p>To<br><span class="address">{{ $to }}</span><br>{{ $order->delivery['phone'] }}</p></div>
<p>Order {{ $order->number() }}, parcel {{ $parcel->number }}@if($parcel->weight_grams), {{ $load::kilos($parcel->weight_grams) }} kg in all @endif</p>
@foreach($parcel->items as $item)
@php($one = $about->get($item->line->product_id))
@php($value = $one?->declared === null ? null : (isset($one->declared[$order->currency]) ? $order->currency : array_key_first($one->declared)))
<section class="piece"><h2>{{ $item->quantity }} × {{ $one?->customs_name ?? $item->line->name }}</h2>
    <ul>
    @if($one?->hs_code)<li>HS code: {{ $one->hs_code }}</li>@endif
    @if($one?->origin_country)<li>Made in: {{ \Locale::getDisplayRegion('-'.$one->origin_country, 'en') }}</li>@endif
    @if($one?->weight_grams)<li>Weight: {{ $load::kilos($one->weight_grams * $item->quantity) }} kg</li>@endif
    @if($value !== null)<li>Value: {{ $money::label($one->declared[$value] * $item->quantity, $value) }} ({{ $value }})</li>@endif
    </ul>
    @if(! $one?->hs_code && ! $one?->origin_country && $value === null)<p>No customs details were entered for this product.</p>@endif</section>
@endforeach
<p class="sign">Date and signature</p>
@endsection
