@extends('layouts.admin')
@section('title', 'Other channels')
@section('content')
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop') }}">Shop</a></div><h1>Other channels</h1><p>Files with your products that another site can read. This site signs up nowhere and sends nothing: a file does something only when you turn it on and give its address to that site yourself. Buyers still pay here.</p></div></div>
@unless(\App\Support\ShopSwitch::Channels->isOn())<div class="notice">This is switched off on the Shop page, so nobody can read any of these files.</div>@endunless
<div class="panel table-scroll"><table><thead><tr><th scope="col">For</th><th scope="col">Now</th><th scope="col">Address</th><th scope="col">Last read</th></tr></thead><tbody>
@foreach($channels as $c)<tr><td><a href="{{ route('admin.shop.channel', $c->key->value) }}">{{ $c->key->label() }}</a></td><td>{{ $c->is_on ? 'On, in '.\App\Support\Money::WORLD[$c->currency] : 'Off' }}</td><td>@if($c->is_on)<code class="preserve">{{ $c->address() }}</code>@else — @endif</td><td>{{ $c->read_at ? $c->read_at->format('j M Y, H:i').' UTC' : 'Never' }}</td></tr>@endforeach
</tbody></table></div>
<p class="muted">Amazon, eBay and Etsy have no such file: they need your own seller account, and orders there are not paid here.</p>
@if(\App\Support\ShopSwitch::Feed->isOn())<p class="muted">There is also an open list at <a href="{{ route('shop.feed') }}">{{ route('shop.feed') }}</a> with each product’s first price. You can turn it off on the Shop page: “{{ \App\Support\ShopSwitch::Feed->label() }}”.</p>@endif
@endsection
