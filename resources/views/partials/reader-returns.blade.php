{{-- What a buyer sends back, and the money for it. --}}
@if(\App\Services\Shop\Returns\Returns::ready())
@php($returns = \App\Models\ShopReturn::query()->with(['order', 'refund'])->whereIn('order_id', \App\Models\ShopOrder::query()->where('email_hash', session('reader_hash'))->select('id'))->latest('id')->limit(30)->get())
@if($returns->isNotEmpty())
    <h2 id="returns">My returns</h2>
    <ul class="account-list">@foreach($returns as $r)<li><a href="{{ route('shop.return.show', [$r->order->uuid, $r->uuid]) }}">{{ $r->said() }}</a>
        <span class="muted"><span translate="no">{{ $r->number }}</span>, <span>{{ $r->created_at->format('j F Y') }}</span></span>
        @if($r->refund?->state === \App\Models\ShopRefund::DONE)<span>We sent money back to you: {{ $r->money() }}.</span>@endif</li>@endforeach</ul>
@endif
@endif
