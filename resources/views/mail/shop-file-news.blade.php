There is a new version of {!! $version->product->name !!}, which you bought from {!! config('app.name') !!}.
@if($version->note)

What is new:
{!! $version->note !!}
@endif

Download it on the page of your order:
{{ route('shop.order', $order->uuid) }}

You asked us to tell you. To stop these emails, press “Stop these emails” on that page.
