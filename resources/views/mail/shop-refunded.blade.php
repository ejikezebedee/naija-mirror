We gave you {!! $refund->amount() !!} back.

Order: {{ $order->number() }}
@if($refund->extra)
This payment came in twice. Your order stays as it is.
@elseif($refund->amount_minor < $order->amount_minor)
This is part of what you paid: {!! $order->total() !!}.
@endif
@if($words)

{!! $words !!}
@endif

It goes to the card or account you paid with. Your bank decides when you see it there.

Your order: {{ route('shop.order', $order->uuid) }}
Questions? {{ route('contact') }}
