Thank you for your order from {!! config('app.name') !!}.

@foreach($order->items as $item)
{!! $item->label() !!}: {!! $item->total($order->currency) !!}
@if($item->later_note && $item->owed)
{!! $item->later_note !!}
@elseif($item->owed)
{{ $item->owed < $item->quantity ? 'Part of this ('.$item->owed.') ' : 'This ' }}waits for new stock. We send it when it is here. Contact us if you do not want to wait.
@endif
@endforeach
@foreach($order->extras() as [$what, $cost])
{!! $what !!}: {!! $cost !!}
@endforeach
Paid: {!! $order->total() !!}
@if($order->taxLabel())
{!! $order->taxLabel() !!}
@endif
@if($order->delivery_days)
Delivery time: {!! $order->delivery_days !!}
@endif
@if($order->billing)

Bill to:
{!! $order->billTo() !!}
@endif

{{ $order->needs_delivery ? 'See your order and any downloads here:' : 'Download it here:' }}
{{ route('shop.order', $order->uuid) }}

Keep this link to yourself: whoever has it can open your order.
@if($order->download_wish)

You agreed to this on {{ $order->download_wish_at?->format('j F Y') }} at {{ $order->download_wish_at?->format('H:i') }} UTC. We confirm it with this email:
{!! $order->download_wish !!}
@endif
@if($order->needs_delivery)
{{ $order->pickup ? 'We email you again when you can collect it.' : 'We email you again when your parcel is on its way.' }}
@endif
@if(\App\Services\Shop\Returns\Returns::isOpen() || \App\Services\Shop\Returns\Returns::canWithdraw())

Do you want to give something back? The page of your order shows how.
@endif

Order: {{ $order->number() }}
Questions? {{ route('contact') }}
