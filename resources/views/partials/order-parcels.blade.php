{{-- What the buyer reads about the parcels of their order. Only what somebody wrote down; no delivery date is guessed. --}}
@php($S = \App\Models\Shipment::class)
@php($collect = $order->pickup !== null)
@php($parcels = $order->shipments()->whereNotNull('sent_at')->with('items.line')->get())
@foreach($parcels as $p)
<div class="order-parcel">
    @if($parcels->count() > 1 || $order->sent_at === null)<h2>Parcel {{ $p->number }}</h2><p translate="no">{{ $p->items->map->label()->join('; ') }}</p>@endif
    <p>@switch($p->status)
        @case($S::DELIVERED){{ $collect ? 'Collected on' : 'Delivered on' }} {{ ($p->delivered_at ?? $p->updated_at)->format('j F Y') }}.@break
        @case($S::UNDELIVERABLE){{ $collect ? 'It was not collected yet.' : 'It could not be delivered.' }} <a href="{{ route('contact') }}">Contact us</a>, so we can help.@break
        @case($S::RETURNED){{ $collect ? 'It was not collected, so we took it back.' : 'It came back to us.' }} <a href="{{ route('contact') }}">Contact us</a>, so we can help.@break
        @case($S::LOST)It was lost on the way. <a href="{{ route('contact') }}">Contact us</a>, so we can help.@break
        @case($S::DAMAGED)It was damaged on the way. <a href="{{ route('contact') }}">Contact us</a>, so we can help.@break
        @default{{ $collect ? 'It is ready. You can collect it since '.$p->sent_at->format('j F Y').'.' : 'Your parcel was sent on '.$p->sent_at->format('j F Y').'.' }}
    @endswitch</p>
    @if($p->carrier_name || $p->tracking)<p>@if($p->carrier_name)Carrier: {{ $p->carrier_name }}. @endif @if($p->tracking)Tracking: <strong>{{ $p->tracking }}</strong>@endif @if(\App\Services\Shop\Shipping\Tracking::isLink($p->tracking_url))<a href="{{ $p->tracking_url }}" target="_blank" rel="noopener noreferrer nofollow">Follow your parcel<span class="sr-only"> {{ $p->number }} on the website of the carrier</span></a>@endif</p>@endif
</div>
@endforeach
@if($order->sent_at === null)<p>{{ $parcels->isEmpty() ? ($collect ? 'We email you when you can collect it.' : 'We email you when your parcel is on its way.') : ($collect ? 'The rest is not ready yet. We email you.' : 'The rest follows in another parcel. We email you.') }}</p>@endif
