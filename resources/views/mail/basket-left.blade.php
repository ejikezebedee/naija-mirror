You left this in your cart at {!! config('app.name') !!}:

@foreach($names as $name)
{!! $name !!}
@endforeach

Your cart: {{ route('shop.cart') }}

Sign in with this email address to see it. Prices and what is left can change until you order.

You get this email because you asked for it in your account. Stop it with one click:
{!! $stop !!}
@if($address)

{!! $address !!}
@endif
