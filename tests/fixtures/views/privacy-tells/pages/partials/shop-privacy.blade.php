{{-- The text about the shop as it is once it tells of BackInStock (tests only). --}}
<section class="article-body" id="shop">
@if(\App\Services\Shop\BackInStock::isOpen() || \App\Support\Tables::hasRows('shop_restock_wishes'))<p>If you ask us to tell you when something is back</p>@endif
</section>
