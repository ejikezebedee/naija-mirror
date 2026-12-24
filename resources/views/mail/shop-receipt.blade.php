Thank you for your order from {!! config('app.name') !!}.

@foreach($order->items as $item)
{!! $item->label() !!}: {!! $item->total($order->currency) !!}
@endforeach
@if($order->needs_delivery)
Delivery: {!! $order->delivery_minor === 0 ? 'Free' : \App\Support\Money::label($order->delivery_minor, $order->currency) !!}
@endif
Paid: {!! $order->total() !!}

{{ $order->needs_delivery ? 'See your order and any downloads here:' : 'Download it here:' }}
{{ route('shop.order', $order->uuid) }}

Keep this link to yourself: whoever has it can open your order.
@if($order->needs_delivery)
We email you again when your parcel is on its way.
@endif

Order: {{ $order->number() }}
Questions? {{ route('contact') }}
