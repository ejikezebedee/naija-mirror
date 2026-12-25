{{-- What this browser opened in the shop (App\Support\LookedAt). $looked = products, $currencies as on the page. --}}
@if($looked->isNotEmpty())
<section class="shop-shelf price-choice" aria-labelledby="looked-title">
    <div class="room-head"><h2 id="looked-title">You looked at</h2></div>
    <div class="product-grid">@foreach($looked as $product)@include('partials.product-card', ['level' => 3])@endforeach</div>
    <form method="post" action="{{ route('shop.looked.forget') }}">@csrf<p class="muted">Only this browser knows this, for two hours at most.</p><button class="save-later">Forget this list</button></form>
</section>
@endif
