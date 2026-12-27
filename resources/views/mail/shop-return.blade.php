@php($link = route('shop.return.show', [$order->uuid, $return->uuid]))
@switch($what)
@case('asked')
@if($return->isByShop())
We had to cancel this order, so nothing of it will be sent.
@if($order->amount_minor > 0)

We give your money back to the card or account you paid with, and write to you when we have done it.
@endif
@elseif($return->kind === \App\Models\ShopReturn::WITHDRAWAL)
You told us that you withdraw from this order. We got it on {{ $return->withdrew_at?->format('j F Y') }} at {{ $return->withdrew_at?->format('H:i') }} UTC.

Keep this email. We look at it now and write to you what happens next.
@else
We got your request. We look at it and write to you.
@endif
@break
@case('objected')
You asked us to look at it again. We do that and write to you.
@break
@case('approved')
We accepted your request.

@if($return->send_back)
@if($items->contains(fn ($i) => $i->comesBack() < $i->quantity))
Please send this back:
@foreach($items->filter(fn ($i) => $i->comesBack() > 0) as $item)
{!! $item->label($item->comesBack()) !!}
@endforeach

We do not send the rest any more, and you do not have to send files back.

@endif
Please send it to:

{!! $rules['address'] !!}

Write {{ $return->number }} on the parcel, or print the label here:
{{ route('shop.return.label', [$order->uuid, $return->uuid]) }}
@if($return->pays === 'buyer')

You pay for sending it back.
@elseif($return->pays === 'shop')

We pay for sending it back.
@endif
@else
You do not have to send anything back.
@endif
@break
@case('refused')
We looked at your request and cannot accept it.
@break
@case('received')
Your parcel arrived. We check it now and write to you.
@break
@case('money')
We gave you {!! $return->money() !!} back.

It goes to the card or account you paid with. Your bank decides when you see it there.
@break
@case('closed')
Your return is finished.
@break
@endswitch
@if($return->answer && (in_array($what, ['approved', 'refused', 'money', 'closed'], true) || $return->isByShop()))

{!! $return->answer !!}
@endif
@if($what === 'refused' && $return->canObject())

If you see it differently, you can ask us once to look again:
{{ $link }}
@endif

What it is about:
@foreach($items as $item)
{!! $item->label() !!}
@endforeach

Return: {{ $return->number }}
Order: {{ $order->number() }}
See how it stands: {{ $link }}

Keep these links to yourself: whoever has them can open your order.
