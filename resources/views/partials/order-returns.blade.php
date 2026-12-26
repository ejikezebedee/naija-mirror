{{-- On the page of an order: its returns, and how to ask for one. --}}
@if(\App\Services\Shop\Returns\Returns::ready())
@php([$asked, $left] = [$order->returns()->get(), \App\Services\Shop\Returns\Returns::left($order)])
@if($asked->isNotEmpty())<h2>Your returns and withdrawals</h2>
<ul>@foreach($asked as $r)<li><a href="{{ route('shop.return.show', [$order->uuid, $r->uuid]) }}">{{ $r->number }}</a>: {{ $r->said() }}</li>@endforeach</ul>@endif
@php($withdraw = \App\Services\Shop\Returns\Returns::canWithdraw() && $order->isPaid() && ($left !== [] || \App\Services\Shop\Returns\Returns::covered($order)->isNotEmpty()))
@if($left !== [] || $withdraw)<p class="return-links">@if($left !== [] && \App\Services\Shop\Returns\Returns::isOpen())<a href="{{ route('shop.return', $order->uuid) }}">Send something back</a>@endif @if($withdraw)<a href="{{ route('shop.order.withdraw', $order->uuid) }}">Withdraw from this order</a>@endif</p>@endif
@endif
