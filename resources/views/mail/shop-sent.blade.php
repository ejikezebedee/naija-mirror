Good news: your order {{ $order->number() }} from {!! config('app.name') !!} is on its way.

@foreach($order->items as $item)
{!! $item->label() !!}
@endforeach
@if($order->tracking)

Tracking: {!! $order->tracking !!}
@endif

Your order: {{ route('shop.order', $order->uuid) }}
Questions? {{ route('contact') }}
