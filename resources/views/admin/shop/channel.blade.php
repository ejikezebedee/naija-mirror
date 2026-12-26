@extends('layouts.admin')
@section('title', $channel->key->label())
@section('content')
@php($in = $products->whereNull('why')->count())
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop') }}">Shop</a> / <a href="{{ route('admin.shop.channels') }}">Other channels</a></div><h1>{{ $channel->key->label() }}</h1><p>{{ $channel->key->help() }}</p></div><div><a class="pill" href="{{ route('admin.shop.channel.file', $channel->key->value) }}">Look at the file</a></div></div>
@unless(\App\Support\ShopSwitch::Channels->isOn())<div class="notice">This is switched off on the Shop page, so nobody can read this file.</div>@endunless
<form class="panel" method="post" action="{{ route('admin.shop.channel.update', $channel->key->value) }}">@csrf @method('PUT')<h2>{{ $channel->is_on ? 'The file is on' : 'The file is off' }}</h2>
@if($channel->is_on)<p>Its address: <code class="preserve">{{ $channel->address() }}</code></p><p class="muted">{{ $channel->read_at ? 'Last read on '.$channel->read_at->format('j F Y, H:i').' UTC.' : 'Nobody read it yet.' }} It always has today’s prices and what is left, at most ten minutes old.</p>@endif
<label>Currency of the prices<select name="currency">@foreach(\App\Support\Money::WORLD as $code => $name)<option value="{{ $code }}" @selected(old('currency', $channel->currency) === $code)>{{ $name }}</option>@endforeach</select></label>
<p class="muted">Only products that you gave a price in this currency are in the file. The site never converts a price.</p>
@if($channel->is_on)<button class="primary" name="on" value="1">Save</button> <button name="on" value="0">Turn off</button>@else<button class="primary" name="on" value="1">Turn on</button> <button name="on" value="0">Save, still off</button>@endif</form>
@if($channel->is_on)<form class="panel" method="post" action="{{ route('admin.shop.channel.address', $channel->key->value) }}">@csrf<p>Somebody has the address who should not? Make a new one. The old one stops working at once.</p><button>Make a new address</button></form>@endif
<div class="panel"><h2>Products</h2><p>{{ $in }} of {{ $products->count() }} on show {{ $in === 1 ? 'is' : 'are' }} in the file. Downloads are never in it.</p>
@forelse($products as $one)
<details><summary>{{ $one['product']->name }}: {{ $one['why'] === null ? 'in the file' : 'not in the file. '.$one['why'] }}</summary>
<form method="post" action="{{ route('admin.shop.channel.product', [$channel->key->value, $one['product']]) }}">@csrf @method('PUT')
<label>Name in this file<input name="title" maxlength="150" value="{{ $one['change']?->title }}" placeholder="{{ $one['product']->name }}"></label>
<label>Description in this file<textarea name="description" rows="3" maxlength="5000">{{ $one['change']?->description }}</textarea></label>
<p class="muted">Empty: what your product page says.</p>
<label class="check"><input type="checkbox" name="left_out" value="1" @checked($one['change']?->left_out)> Leave it out of this file</label>
<button>Save</button></form></details>
@empty<p>No products are on show.</p>@endforelse
</div>
@endsection
