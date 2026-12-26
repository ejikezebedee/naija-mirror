@extends('admin.shop.papers.layout')
@section('title', 'Packing list')
@section('paper')
<h1>Packing list</h1>
<p>{{ config('app.name') }}, {{ now()->format('j F Y') }}. {{ $lines->count() }} {{ $lines->count() === 1 ? 'order' : 'orders' }}.</p>
@foreach($held as $o)<p>Order {{ $o->number() }} is on hold and not in this list.</p>@endforeach
@foreach($away as $l)<p>Order {{ $l['order']->number() }}: {{ $l['pieces'] }} × {{ $l['item']->name }}{{ $l['item']->option === null ? '' : ', '.$l['item']->option }} {{ $l['pieces'] === 1 ? 'is' : 'are' }} with a supplier and not in this list.</p>@endforeach
@foreach($nothing as $o)<p>Nothing is left to pack for order {{ $o->number() }}.</p>@endforeach
@if($lines->isEmpty())<p>There is nothing to pack.</p>@else
<h2>Take from the shelf</h2>
<table><thead><tr><th scope="col">What</th><th scope="col">Code</th><th scope="col">Shelf</th><th scope="col">Pieces</th><th scope="col">Taken</th></tr></thead><tbody>
@foreach($shelf as $s)<tr><td>{{ $s['item']->name }}{{ $s['item']->option === null ? '' : ', '.$s['item']->option }}</td><td>{{ $s['item']->sku }}</td><td>{{ $s['shelf'] }}</td><td>{{ $s['pieces'] }}</td><td class="tick"></td></tr>@endforeach
</tbody></table>
<h2>What goes into each order</h2>
@foreach($lines as $same)@php($o = $same->first()['order'])
<section class="piece"><h2>Order {{ $o->number() }}, {{ $o->paid_at?->format('j F Y') }}</h2>
@if($o->pickup)<p>To collect at {{ $o->pickup['name'] }}</p>@endif
<table><tbody>@foreach($same as $l)<tr><td>{{ $l['item']->name }}{{ $l['item']->option === null ? '' : ', '.$l['item']->option }}@if($l['item']->owed) ({{ $l['item']->owed }} not in stock yet)@endif</td><td>{{ $l['item']->sku }}</td><td>{{ $l['pieces'] }}</td><td class="tick"></td></tr>@endforeach</tbody></table>
@if($o->wrap_minor !== null)<p>Wrap it as a gift.</p>@endif</section>
@endforeach
@endif
@endsection
