@extends('layouts.admin')
@section('title', $company->name)
@section('content')
@php($d = $company->details ?? [])
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop') }}">Shop</a> / <a href="{{ route('admin.shop.wholesale') }}">Companies</a></div><h1>{{ $company->name }}</h1><p>{{ \App\Models\ShopCompany::STATES[$company->status] }}. Asked on {{ $company->created_at->format('j F Y') }}.</p></div></div>
<div class="panel"><h2>What they told you</h2><p class="muted">The site checks none of this. Look the company up yourself before you accept it.</p>
<ul class="plain-list">@foreach(['registration_number' => 'Registration number', 'tax_number' => 'Tax number', 'street' => 'Street address', 'city' => 'Town or city', 'region' => 'State or region', 'postcode' => 'Postcode', 'country' => 'Country', 'phone' => 'Phone'] as $key => $label)@isset($d[$key])<li>{{ $label }}: {{ $key === 'country' ? \Locale::getDisplayRegion('-'.$d[$key], 'en') : $d[$key] }}</li>@endisset @endforeach</ul>
@isset($d['words'])<p class="preserve">{{ $d['words'] }}</p>@endisset
<h3>People</h3><ul class="plain-list">@foreach($company->people as $p)<li>{{ $p->name }}, {{ $p->email }}. {{ $p->is_main ? 'Looks after the account' : ($p->may_order ? 'May order' : 'May not order') }}.</li>@endforeach</ul></div>
<form class="panel" method="post" action="{{ route('admin.shop.company.decide', $company) }}">@csrf @method('PUT')<h2>Your answer</h2>
<label>Prices this company pays<select name="price_list"><option value="">Choose</option>@foreach($lists as $id => $name)<option value="{{ $id }}" @selected((int) old('price_list', $company->price_list_id) === $id)>{{ $name }}</option>@endforeach</select></label>
@if($lists->isEmpty())<p class="muted">You have no price list yet. <a href="{{ route('admin.shop.wholesale') }}">Make one first</a>.</p>@endif
<label>Who looks after them (the company sees the name)<select name="manager"><option value="">Nobody</option>@foreach($staff as $id => $name)<option value="{{ $id }}" @selected((int) old('manager', $company->manager_id) === $id)>{{ $name }}</option>@endforeach</select></label>
<label>What you write to them<textarea name="answer" rows="4" maxlength="2000">{{ old('answer', $company->answer) }}</textarea></label>
<label>Note, only for you<textarea name="note" rows="3" maxlength="2000">{{ old('note', $company->note) }}</textarea></label>
@if($company->status === 'accepted')<button class="primary" name="do" value="save">Save</button> <button name="do" value="close">Close this company account</button>
@else<button class="primary" name="do" value="accept">{{ $company->status === 'asked' ? 'Accept' : 'Open again' }}</button> @if($company->status === 'asked')<button name="do" value="refuse">Refuse</button>@endif @endif
<p class="muted">They get an email when you accept, refuse or close. “Save” sends nothing.</p></form>
<div class="panel table-scroll"><h2>Orders</h2><table><thead><tr><th scope="col">Order</th><th scope="col">Their number</th><th scope="col">By</th><th scope="col">Total</th><th scope="col">Now</th></tr></thead><tbody>
@forelse($orders as $o)<tr><td><a href="{{ route('admin.shop.order', $o->order_id) }}">{{ $o->order->number() }}</a></td><td>{{ $o->po_number }}</td><td>{{ $o->person?->name }}</td><td>{{ $o->order->total() }}</td><td>{{ $o->order->statusLabel() }}</td></tr>
@empty<tr><td colspan="5">None yet.</td></tr>@endforelse
</tbody></table></div>
@if($quotes->isNotEmpty())<div class="panel"><h2>Offers</h2><ul class="plain-list">@foreach($quotes as $q)<li><a href="{{ route('admin.shop.quote', $q) }}">{{ $q->number() }}</a>, {{ $q->created_at->format('j M Y') }}</li>@endforeach</ul></div>@endif
@endsection
