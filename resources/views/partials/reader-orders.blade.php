{{-- What a signed-in buyer bought. Needs only the orders, so it also shows while a release is adding newer tables. --}}
@php($bought = \App\Support\Tables::ready('shop_orders') ? \App\Models\ShopOrder::query()->with('items')->where('email_hash', session('reader_hash'))->where('status', '!=', \App\Models\ShopOrder::PENDING)->latest('paid_at')->limit(50)->get() : collect())
@if($bought->isNotEmpty())
    <h2 id="orders">What you bought</h2>
    <ul class="account-list">
    @foreach($bought as $o)
        <li>
            <a href="{{ route('shop.order', $o->uuid) }}" translate="no">{{ $o->items->map->label()->join('; ') }}</a>
            <span><span>{{ $o->paid_at?->format('j F Y') }}</span>, <span>{{ $o->total() }}</span>. @if($o->refunded_at)<span>Refunded on {{ $o->refunded_at->format('j F Y') }}</span>@else<span>{{ $o->statusLabel() }}</span>@endif</span>
            @if(\App\Support\Shop::enabled() && \App\Services\Shop\Customers::ready())<form method="post" action="{{ route('reader.again', $o->uuid) }}">@csrf<button class="plain">Buy again<span class="sr-only" translate="no"> {{ $o->number() }}</span></button></form>@endif
        </li>
    @endforeach
    </ul>
@endif
