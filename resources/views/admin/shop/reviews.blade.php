@extends('layouts.admin')
@section('title', 'Reviews')
@section('content')
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop') }}">Shop</a></div><h1>Reviews</h1><p>Only people with a paid order can write one. You decide whether it appears; nobody can change its words. Approve honest reviews also when they are not kind: showing only the good ones misleads buyers.</p></div></div>
@include('admin.shop.marketing-links')
@unless(\App\Support\ShopSwitch::Reviews->isOn())<div class="notice">Reviews are switched off on the Shop page, so none is shown.</div>@endunless
<section class="panel" aria-labelledby="reviews-waiting"><h2 id="reviews-waiting">Waiting for you</h2>
@forelse($waiting as $review)@include('admin.shop.review-line')@empty<p>No review is waiting.</p>@endforelse
</section>
@if($decided->isNotEmpty())
<section class="panel" aria-labelledby="reviews-decided"><h2 id="reviews-decided">Decided</h2>
@foreach($decided as $review)@include('admin.shop.review-line')@endforeach
{{ $decided->links() }}
</section>
@endif
@endsection
