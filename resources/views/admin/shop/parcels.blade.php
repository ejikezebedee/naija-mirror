{{-- The parcels of one order: packing, papers, and what happened to each. Writes go through App\Services\Shop\Shipping\Parcels. --}}
@php([$S, $load, $collect] = [\App\Models\Shipment::class, \App\Services\Shop\Shipping\Load::class, $order->pickup !== null])
@php([$sends, $buyers, $paidFor] = [auth()->user()->canAccess('shop.send'), auth()->user()->canAccess('shop.customers'), auth()->user()->canAccess('shop.money')])
@php($parcels = $order->shipments()->with(['items.line', 'events'])->get())
@php($left = $order->isPaid() ? array_filter(\App\Services\Shop\Shipping\Parcels::left($order)) : [])
@php($abroad = ! $collect && ($order->delivery['country'] ?? 'NG') !== 'NG')
@if($order->sent_at && $parcels->isEmpty())
<form class="panel" method="post" action="{{ route('admin.shop.order.sent', $order) }}">@csrf
    <h2>Sent {{ $order->sent_at->format('j F Y') }}</h2>
    @if($sends && $order->isPaid())<label>Tracking number or link (optional)<input name="tracking" maxlength="200" value="{{ old('tracking', $order->tracking) }}"></label><button class="primary">Save the tracking</button>@elseif($buyers && $order->tracking)<p>Tracking: {{ $order->tracking }}</p>@endif
</form>
@endif
@if($parcels->isNotEmpty())
<section class="panel"><h2>{{ $collect ? 'What is ready' : 'Parcels' }}</h2>
    @foreach($parcels as $p)
    <article class="parcel" aria-labelledby="parcel-{{ $p->id }}">
        <h3 id="parcel-{{ $p->id }}">Parcel {{ $p->number }}: {{ $S::label($p->status, $collect) }}</h3>
        <p>{{ $p->items->map->label()->join('; ') }}@if($p->weight_grams), {{ $load::kilos($p->weight_grams) }} kg @endif</p>
        @if($p->carrier_name)<p>With {{ $p->carrier_name }}</p>@endif
        @if($p->tracking && $buyers)<p>Tracking: {{ $p->tracking }} @if(\App\Services\Shop\Shipping\Tracking::isLink($p->tracking_url))<a href="{{ $p->tracking_url }}" rel="noopener noreferrer nofollow" target="_blank">Follow it</a>@endif</p>@endif
        @if($paidFor && $p->cost_minor !== null)<p>It cost you {{ \App\Support\Money::label($p->cost_minor, $p->cost_currency) }}. The buyer paid {{ $order->delivery_minor === 0 ? 'nothing' : \App\Support\Money::label($order->delivery_minor, $order->currency) }} for the delivery of the whole order.</p>@endif
        @if($p->status !== $S::CANCELLED)<p class="parcel-papers">Print: <a href="{{ route('admin.shop.parcel.paper', [$p, 'packing']) }}">packing list</a>@if($sends && $buyers && $order->delivery && ! $collect), <a href="{{ route('admin.shop.parcel.paper', [$p, 'label']) }}">address label</a>, <a href="{{ route('admin.shop.parcel.paper', [$p, 'return']) }}">return label</a>@if($abroad), <a href="{{ route('admin.shop.parcel.paper', [$p, 'customs']) }}">customs paper</a>@endif @endif</p>@endif
        @if($sends)
        @if($p->status === $S::PACKING)
        <form method="post" action="{{ route('admin.shop.parcel.status', $p) }}" data-once>@csrf <input type="hidden" name="status" value="sent">
            @unless($collect)@include('admin.shop.parcel-fields', ['at' => 'go'.$p->id, 'carrier' => $p->carrier_name, 'tracking' => $p->tracking, 'weight' => $p->weight_grams, 'cost' => $p])@endunless
            <button class="primary">{{ $collect ? 'It is ready. Tell the buyer' : 'It has left. Tell the buyer' }}</button></form>
        <form method="post" action="{{ route('admin.shop.parcel.status', $p) }}" data-once>@csrf <input type="hidden" name="status" value="cancelled"><button>Unpack it again</button></form>
        @elseif($S::NEXT[$p->status] !== [])
        <details><summary>What happened to it?</summary>
            @foreach($S::NEXT[$p->status] as $next)
            <form method="post" action="{{ route('admin.shop.parcel.status', $p) }}" data-once>@csrf <input type="hidden" name="status" value="{{ $next }}">
                @if(in_array($next, [$S::UNDELIVERABLE, $S::RETURNED], true))<label>Why (optional)<select name="reason"><option value="">Not said</option>@foreach($S::REASONS as $key => $why)<option value="{{ $key }}">{{ $why }}</option>@endforeach</select></label>@endif
                @if($next === $S::RETURNED && Gate::allows('shop.stock') && \App\Services\Shop\Stock::hasBook())<label class="check"><input type="checkbox" name="put_back" value="1"> Put the pieces into the stock: others may buy them</label>@endif
                <button>{{ $S::label($next, $collect) }}</button></form>
            @endforeach
            <p class="muted">When a parcel is lost, damaged or back, you can pack its pieces again below. New pieces for a lost or damaged one come out of your stock.</p>
        </details>
        @unless($collect)<details><summary>Correct the carrier or the tracking</summary><form method="post" action="{{ route('admin.shop.parcel.update', $p) }}">@csrf @method('PUT')
            @include('admin.shop.parcel-fields', ['at' => 'fix'.$p->id, 'carrier' => $p->carrier_name, 'tracking' => $p->tracking, 'weight' => $p->weight_grams, 'cost' => $p])<button>Save</button></form></details>@endunless
        @endif
        @endif
        <details><summary>History of this parcel</summary><ul class="plain-list">@foreach($p->events as $e)<li>{{ $e->created_at->format('j M Y, H:i') }}: {{ $S::label($e->status, $collect) }}{{ $e->reason ? '. '.($S::REASONS[$e->reason] ?? $e->reason) : '' }}</li>@endforeach</ul></details>
    </article>
    @endforeach
</section>
@endif
@if($sends && $left !== [] && ! \App\Services\Shop\OrderDesk::holds($order))
<form class="panel" method="post" action="{{ route('admin.shop.parcel.store', $order) }}" data-once>@csrf <input type="hidden" name="form" value="{{ old('form', (string) \Illuminate\Support\Str::uuid()) }}">
    <h2>{{ $collect ? 'Get the order ready' : ($parcels->isEmpty() ? 'Send the parcel' : 'Send another parcel') }}</h2>
    @error('pieces')<p class="error">{{ $message }}</p>@enderror
    <p class="muted">Everything that is left is filled in. Write smaller numbers to {{ $collect ? 'give it out in parts' : 'send it in more than one parcel' }}.</p>
    <div class="parcel-pieces">@foreach($order->items->whereIn('id', array_keys($left)) as $item)<label for="piece-{{ $item->id }}">{{ $item->name }}{{ $item->option === null ? '' : ', '.$item->option }} <span class="muted">({{ $left[$item->id] }} left{{ $item->owed ? ', '.$item->owed.' not in stock yet' : '' }})</span></label><input id="piece-{{ $item->id }}" type="number" inputmode="numeric" min="0" max="{{ $left[$item->id] }}" name="pieces[{{ $item->id }}]" value="{{ old('pieces.'.$item->id, $left[$item->id]) }}">@endforeach</div>
    @unless($collect)@include('admin.shop.parcel-fields', ['at' => 'new', 'carrier' => old('carrier_name'), 'tracking' => old('tracking'), 'weight' => null, 'cost' => null])@endunless
    <button class="primary" name="do" value="send">{{ $collect ? 'It is ready. Tell the buyer' : 'I have sent it. Tell the buyer' }}</button>
    <button name="do" value="prepare">{{ $collect ? 'Pack it first' : 'Pack it first and print the papers' }}</button>
</form>
@endif
