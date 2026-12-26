We are getting new pieces ready for your return {{ $return->number }}. You pay nothing.

@foreach($order->items as $item)
{!! $item->label() !!}
@endforeach

{{ $order->pickup ? 'We email you again when you can collect it.' : 'We email you again when your parcel is on its way.' }}

See it here: {{ route('shop.order', $order->uuid) }}
Keep this link to yourself: whoever has it can open your order.

Order: {{ $order->number() }}
