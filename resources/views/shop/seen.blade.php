{{-- At the end of a product's page (shop.js): only for this browser, from its own session. --}}
@php($quick = \App\Support\ShopSwitch::Quick->isOn())
@if($like->isNotEmpty())
<section class="shop-shelf" aria-labelledby="like-title">
    <div class="room-head"><h2 id="like-title">Like what you looked at</h2></div>
    <div class="product-grid">@foreach($like as $product)@include('partials.product-card', ['level' => 3])@endforeach</div>
</section>
@endif
@include('partials.shop-looked')
