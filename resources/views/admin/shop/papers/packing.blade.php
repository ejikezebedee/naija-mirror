@extends('admin.shop.papers.layout')
@section('title', 'Packing list')
@section('paper')
<h1>Packing list</h1>
<p>{{ config('app.name') }}. Order {{ $order->number() }}, {{ $order->paid_at?->format('j F Y') }}. Parcel {{ $parcel->number }}{{ $of > 1 ? ' of '.$of.' so far' : '' }}.</p>
@if($to)<p class="address">{{ $to }}</p>@endif
@if($order->pickup)<p>To collect at {{ $order->pickup['name'] }}</p>@endif
<table><thead><tr><th scope="col">What</th><th scope="col">Code</th><th scope="col">Pieces</th><th scope="col">Packed</th></tr></thead><tbody>
@foreach($parcel->items as $item)<tr><td>{{ $item->line->name }}{{ $item->line->option === null ? '' : ', '.$item->line->option }}</td><td>{{ $item->line->sku }}</td><td>{{ $item->quantity }}</td><td class="tick"></td></tr>@endforeach
</tbody></table>
@if($order->wrap_minor !== null)<p>Wrap it as a gift.</p>@endif
@if($to && $order->gift_message)<p>Message for the gift card:</p><p class="address">{{ $order->gift_message }}</p>@endif
@endsection
