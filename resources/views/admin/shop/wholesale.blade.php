@extends('layouts.admin')
@section('title', 'Companies')
@section('content')
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop') }}">Shop</a></div><h1>Companies</h1><p>For companies that buy many pieces. They ask, you say yes, and they pay the prices you type here. They pay online like everybody else.</p></div></div>
@unless(\App\Support\ShopSwitch::Wholesale->isOn())<div class="notice">This is switched off on the Shop page, so companies see nothing of it.</div>@endunless
@if($words === null)<div class="notice">Companies see nothing yet. Write the words for them below.</div>@endif
<div class="panel table-scroll"><h2>Companies</h2><table><thead><tr><th scope="col">Company</th><th scope="col">Now</th><th scope="col">Prices</th><th scope="col">Orders</th></tr></thead><tbody>
@forelse($companies as $c)<tr><td><a href="{{ route('admin.shop.company', $c) }}">{{ $c->name }}</a></td><td>@if($c->status === 'asked')<strong>{{ \App\Models\ShopCompany::STATES[$c->status] }}</strong>@else{{ \App\Models\ShopCompany::STATES[$c->status] }}@endif</td><td>{{ $c->priceList->name ?? '—' }}</td><td>{{ $c->orders_count }}</td></tr>
@empty<tr><td colspan="4">No company asked yet.</td></tr>@endforelse
</tbody></table>{{ $companies->links() }}</div>
@if($quotes->isNotEmpty())
<div class="panel table-scroll"><h2>They ask for a price</h2><table><thead><tr><th scope="col">Offer</th><th scope="col">Company</th><th scope="col">Asked</th><th scope="col">Now</th></tr></thead><tbody>
@foreach($quotes as $q)<tr><td><a href="{{ route('admin.shop.quote', $q) }}">{{ $q->number() }}</a></td><td>{{ $q->company->name }}</td><td>{{ $q->created_at->format('j M Y') }}</td><td>@if($q->status === 'asked')<strong>Waits for your price</strong>@else{{ $q->isOver() ? 'Offered, over' : 'Offered until '.$q->valid_until->format('j M Y') }}@endif</td></tr>@endforeach
</tbody></table></div>
@endif
<div class="panel table-scroll"><h2>Price lists</h2><table><thead><tr><th scope="col">List</th><th scope="col">Prices</th><th scope="col">Companies</th></tr></thead><tbody>
@forelse($lists as $l)<tr><td><a href="{{ route('admin.shop.price-list', $l) }}">{{ $l->name }}</a></td><td>{{ $l->lines_count }}</td><td>{{ $l->companies_count }}</td></tr>
@empty<tr><td colspan="3">No price lists yet. A company needs one before you can accept it.</td></tr>@endforelse
</tbody></table></div>
<form class="panel" method="post" action="{{ route('admin.shop.price-list.store') }}" data-once>@csrf <h2>New price list</h2>
<label>Name, only for you<input name="name" required maxlength="80" value="{{ old('name') }}"></label>
<button class="primary">Make it</button></form>
<form class="panel" method="post" action="{{ route('admin.shop.wholesale.words') }}">@csrf @method('PUT')<h2>What companies read first</h2>
<label>Your words, for example who can ask and from how many pieces<textarea name="words" rows="6" maxlength="3000">{{ old('words', $words) }}</textarea></label>
<button class="primary">Save</button><p class="muted">When this is filled in, companies can open <a href="{{ route('shop.wholesale') }}">{{ route('shop.wholesale') }}</a>, and signed-in customers find the link in their account. Empty: nobody sees it.</p></form>
@endsection
