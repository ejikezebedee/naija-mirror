@extends('layouts.admin')
@section('title', 'Suppliers for order '.$order->number())
@section('content')
@php($money = \App\Support\Money::class)
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop.orders') }}">Orders</a> / <a href="{{ route('admin.shop.order', $order) }}">{{ $order->number() }}</a></div><h1>Who makes order {{ $order->number() }}?</h1>
    <p>Choose a supplier for what you do not have here. You can split one order over several suppliers. Nothing is sent from this page.</p></div></div>
@include('admin.shop.stock-links')
@unless($order->toSend())<div class="notice">This order does not wait for a parcel any more, so nothing new can be ordered for it.</div>@endunless
@if($items->isEmpty())<div class="panel"><p>There is nothing to make or to send in this order.</p></div>@endif
@can('shop.purchases')
@if($items->isNotEmpty() && $order->toSend())
<form class="panel" method="post" action="{{ route('admin.shop.order.split', $order) }}" data-once>@csrf <input type="hidden" name="form" value="{{ old('form', (string) \Illuminate\Support\Str::uuid()) }}">
    <h2>Order from suppliers</h2>
    @foreach($items as $item)
    @php($left = $free[$item->id])
    <fieldset class="supply-line"><legend>{{ $item->label() }}</legend>
        @if($item->owed)<p>{{ $item->owed }} of these {{ $item->owed === 1 ? 'was' : 'were' }} not in your stock when the buyer paid.</p>@endif
        @if($left === 0)<p>All pieces are ordered or made here.</p>
        @elseif($choices[$item->id] === [])<p>You have no supplier in use. <a href="{{ route('admin.shop.suppliers') }}">Add one first</a>.</p>
        @else
        <div class="field-pair"><label>Supplier<select name="lines[{{ $item->id }}][supplier]"><option value="">None, I have it here</option>@foreach($choices[$item->id] as ['supplier' => $s, 'offer' => $offer])<option value="{{ $s->id }}" @selected((string) old('lines.'.$item->id.'.supplier') === (string) $s->id)>{{ $s->name }}{{ $offer === null ? '' : ($offer->cost_minor === null ? ', has it' : ', '.$money::label($offer->cost_minor, $offer->currency).' each') }}</option>@endforeach</select></label>
        <label>How many<input type="number" name="lines[{{ $item->id }}][quantity]" min="0" max="{{ $left }}" inputmode="numeric" value="{{ old('lines.'.$item->id.'.quantity', $left) }}"></label></div>
        @php($known = array_filter($choices[$item->id], fn ($c) => $c['offer'] !== null))
        @if($known !== [])<div class="table-scroll"><table><caption>What you wrote down about them</caption><thead><tr><th scope="col">Supplier</th><th scope="col">One costs</th><th scope="col">They have</th><th scope="col">At least</th><th scope="col">Days they need</th></tr></thead><tbody>
            @foreach($known as ['supplier' => $s, 'offer' => $offer])<tr><td>{{ $s->name }}</td><td>{{ $offer->cost_minor === null ? '' : $money::label($offer->cost_minor, $offer->currency) }}</td><td>{{ $offer->available }}@if($offer->checked_at)<br><span class="muted">on {{ $offer->checked_at->format('j M Y') }}</span>@endif @if($offer->available !== null && $offer->available < $left)<br><strong>Not enough</strong>@endif</td><td>{{ $offer->min_quantity }}@if($offer->min_quantity > $left)<br><strong>You need fewer</strong>@endif</td><td>{{ $s->days() }}</td></tr>@endforeach
        </tbody></table></div>@endif
        @endif
    </fieldset>
    @endforeach
    <button class="primary">Write it down for approval</button>
    <p class="muted">These pieces are for this buyer only. They do not go into your stock.</p>
</form>
@endif
@endcan
@if($supplierOrders->isNotEmpty())
<div class="panel table-scroll"><h2>Supplier orders</h2><table><thead><tr><th scope="col">Number</th><th scope="col">Supplier</th><th scope="col">What</th><th scope="col">State</th></tr></thead><tbody>
    @foreach($supplierOrders as $s)<tr><td><a href="{{ route('admin.shop.supplier-orders.show', $s) }}">{{ $s->number() }}</a></td><td>{{ $s->supplier->name }}</td><td>{{ $s->lines->map(fn ($l) => $l->quantity.' × '.$l->label())->join('; ') }}</td><td>{{ $s::STATUSES[$s->status] }}{{ $s->isLate() ? ', late' : '' }}{{ $s->ended_note ? ': '.$s->ended_note : '' }}</td></tr>@endforeach
</tbody></table></div>
@endif
<div class="panel table-scroll"><h2>Production jobs</h2>
    @if($jobs->isNotEmpty())<table><thead><tr><th scope="col">Job</th><th scope="col">What</th><th scope="col">Made by</th><th scope="col">State</th></tr></thead><tbody>
    @foreach($jobs as $j)<tr><td>@can('shop.production')<a href="{{ route('admin.shop.production.show', $j) }}">{{ $j->number() }}</a>@else{{ $j->number() }}@endcan</td><td>{{ $j->quantity }} × {{ $j->label() }}</td><td>{{ $j->maker() }}</td><td>{{ $j->statusLabel() }}{{ $j->isLate() ? ', late' : '' }}</td></tr>@endforeach
    </tbody></table>@else<p>None yet. A job says what to print or sew, and carries the files for the printer.</p>@endif
    @if($good !== [])<p>@foreach($items as $item)@isset($good[$item->id]){{ $item->name }}{{ $item->option === null ? '' : ', '.$item->option }}: {{ $good[$item->id] }} of {{ $item->quantity }} good. @endisset @endforeach</p>@endif
    @can('shop.production')
    @if($items->isNotEmpty() && $order->toSend())
    <form method="post" action="{{ route('admin.shop.order.production', $order) }}" data-once>@csrf<h3>Make jobs</h3><p>First choose the suppliers above. The rest is for your own workshop. Do not tick what lies ready in your stock.</p>
        @foreach($items as $item)<label class="check"><input type="checkbox" name="items[]" value="{{ $item->id }}" @checked($item->artwork_id !== null || isset($made[$item->product_id]))> {{ $item->label() }}</label>@endforeach
        <button>Make the jobs</button></form>
    @endif
    @endcan
</div>
@endsection
