@extends('layouts.admin')
@section('title', \App\Models\ProductRecall::KINDS[$recall->kind].': '.$recall->product_name)
@section('content')
@php($all = \App\Models\ProductRecall::class)
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop.recalls') }}">Recalls and safety warnings</a></div><h1>{{ $recall->product_name }}</h1><p>{{ ['draft' => 'Not public yet.', 'published' => 'Public since '.$recall->published_at?->format('j F Y, H:i').' UTC.', 'ended' => 'Ended. It is no longer on the public page.'][$recall->status] }} {{ $affected === 1 ? 'One paid order has' : $affected.' paid orders have' }} this product.</p></div>@if($recall->status === 'published')<div><a class="pill" href="{{ route('shop.recalls') }}">Public page</a></div>@endif</div>
@error('recall')<div class="notice" role="alert">{{ $message }}</div>@enderror
@if($recall->status !== 'ended')
<form method="post" action="{{ route('admin.shop.recalls.update', $recall) }}">@csrf @method('PUT')
<section class="panel"><h2>Which product</h2>
    <label>What it is<select name="kind">@foreach($all::KINDS as $key => $name)<option value="{{ $key }}" @selected(old('kind', $recall->kind) === $key)>{{ $name }}</option>@endforeach</select></label>
    @if($recall->product?->options)<fieldset><legend>Only these sizes. Tick none when it is about all of them</legend>@foreach(array_keys($recall->product->options) as $size)<label class="check"><input type="checkbox" name="sizes[]" value="{{ $size }}" @checked(in_array((string) $size, (array) old('sizes', $recall->sizes ?? []), true))> {{ $size }}</label>@endforeach</fieldset>@endif
    <div class="field-pair"><label>Paid from (optional)<input type="date" name="sold_from" value="{{ old('sold_from', $recall->sold_from?->format('Y-m-d')) }}"></label><label>Paid until (optional)<input type="date" name="sold_until" value="{{ old('sold_until', $recall->sold_until?->format('Y-m-d')) }}"></label></div>
    <label>How somebody recognises it: the brand, the number on the label and where that is<input name="identifier" maxlength="200" value="{{ old('identifier', $recall->identifier) }}"></label>
</section>
<section class="panel"><h2>What people read</h2>
    <p class="muted">Say clearly what can happen. The law does not allow words that make it sound harmless, like “voluntary” or “as a precaution”, or that nobody was hurt so far. For a recall, the page says “Stop using it immediately” by itself.</p>
    @foreach(['hazard' => ['The danger', 'The danger, in German'], 'todo' => ['What to do now, step by step', 'What to do now, in German']] as $key => [$en, $de])
    <label>{{ $en }}<textarea name="{{ $key }}" rows="4" maxlength="3000">{{ old($key, $recall->$key) }}</textarea></label>
    <label>{{ $de }}<textarea name="{{ $key }}_de" rows="4" maxlength="3000" lang="de">{{ old($key.'_de', $recall->{$key.'_de'}) }}</textarea></label>
    @endforeach
    <fieldset><legend>For a recall: what the buyer can choose from. At least two, free of charge</legend>@foreach($all::REMEDIES as $key => $name)<label class="check"><input type="checkbox" name="remedies[]" value="{{ $key }}" @checked(in_array($key, (array) old('remedies', $recall->remedies ?? []), true))> {{ $name }}</label>@endforeach
    <label class="check"><input type="checkbox" name="only_one" value="1" @checked(old('_token') ? old('only_one') : $recall->only_one)> Only one of them is possible. I asked a lawyer</label></fieldset>
    <label>Phone number that costs the caller nothing (optional, people can always write to you)<input name="phone" type="tel" maxlength="60" value="{{ old('phone', $recall->phone) }}"></label>
</section>
<button class="primary">Save</button>
</form>
@endif
@if($recall->status === 'draft')
<section class="panel"><h2>Publish</h2>
    @if($missing !== [])<p>It still needs:</p><ul>@foreach($missing as $one)<li>{{ $one }}</li>@endforeach</ul>
    @else<form method="post" action="{{ route('admin.shop.recalls.publish', $recall) }}">@csrf
        <label class="check"><input type="checkbox" name="stop" value="1" checked> Take the product out of the shop at the same time</label>
        <label class="check"><input type="checkbox" name="sure" value="1" required> I checked every word</label>
        <button class="primary">Publish</button></form>@endif
    <form method="post" action="{{ route('admin.shop.recalls.destroy', $recall) }}">@csrf @method('DELETE')<button>Delete this draft</button></form>
</section>
@elseif($recall->status === 'published')
<section class="panel"><h2>Tell the buyers</h2>
    @if($untold > 0)<p>{{ $untold === 1 ? 'One buyer was not told yet.' : $untold.' buyers were not told yet.' }} Each gets one email with these words. Whoever got it already does not get it again. Only when the sending broke off can somebody get it twice.</p>
    <form method="post" action="{{ route('admin.shop.recalls.tell', $recall) }}">@csrf <label class="check"><input type="checkbox" name="sure" value="1" required> Yes, email them now</label><button class="primary">{{ $untold === 1 ? 'Email one buyer' : 'Email '.$untold.' buyers' }}</button></form>
    @else<p>Every buyer of this product was told.</p>@endif
    <form method="post" action="{{ route('admin.shop.recalls.end', $recall) }}">@csrf<button>End it, and take it off the public page</button></form>
</section>
@endif
<section class="panel table-scroll"><h2>Orders with this product</h2>
    <table><thead><tr><th scope="col">Order</th><th scope="col">Paid</th><th scope="col">Pieces</th><th scope="col">Email</th></tr></thead><tbody>
    @forelse($orders as $order)<tr><td>@can('shop.orders')<a href="{{ route('admin.shop.order', $order) }}">{{ $order->number() }}</a>@else{{ $order->number() }}@endcan</td><td>{{ $order->paid_at?->format('j M Y') }}</td><td>{{ $order->items->where('product_id', $recall->product_id)->map->label()->join('; ') }}</td><td>{{ isset($told[$order->id]) ? \App\Models\ProductRecallNotice::STATUSES[$told[$order->id]] : 'Not told yet' }}</td></tr>
    @empty<tr><td colspan="4">Nobody bought it.</td></tr>@endforelse
    </tbody></table>{{ $orders->links() }}
</section>
@endsection
