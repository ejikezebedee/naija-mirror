@if(isset($products) && $products->isNotEmpty())
    <section class="shop-shelf" aria-labelledby="shop-shelf-title" data-area="Home: Shop">
        <div class="room-head">
            <h2 id="shop-shelf-title"><a href="{{ route('shop') }}">From the shop</a></h2>
            <a class="room-more" href="{{ route('shop') }}">Visit the shop</a>
        </div>
        <div class="product-grid">@foreach($products as $product)@include('partials.product-card', ['level' => 3])@endforeach</div>
    </section>
@endif
