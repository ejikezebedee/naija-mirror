@if($collect)
Good news: your order {{ $order->number() }} from {!! config('app.name') !!} is ready. Collect it here:
@else
Good news: your order {{ $order->number() }} from {!! config('app.name') !!} is on its way.
@endif
@if($collect)

{!! $order->pickup['name'] !!}
{!! $order->pickup['address'] !!}
@if($order->pickup['hours'])
{!! $order->pickup['hours'] !!}
@endif
@endif

@if($parcel)
@foreach($parcel->items as $item)
{!! $item->label() !!}
@endforeach
@else
@foreach($order->items as $item)
{!! $item->label() !!}
@endforeach
@endif
@if($rest)

{{ $collect ? 'The rest is not ready yet. We email you again.' : 'The rest follows in another parcel.' }}
@endif
@if($parcel?->carrier_name)

Sent with: {!! $parcel->carrier_name !!}
@endif
@if($parcel->tracking ?? $order->tracking)

Tracking: {!! $parcel->tracking ?? $order->tracking !!}
@if($parcel && \App\Services\Shop\Shipping\Tracking::isLink($parcel->tracking_url))
{!! $parcel->tracking_url !!}
@endif
@endif

Your order: {{ route('shop.order', $order->uuid) }}
Questions? {{ route('contact') }}
