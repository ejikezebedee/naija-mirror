@if($order->isGift())
Thank you. You gave {{ $order->quantity }} {{ $order->quantity === 1 ? 'membership' : 'memberships' }} of {!! config('app.name') !!}.
We have emailed each friend a link to start.
@else
{!! $order->kind === \App\Models\MembershipOrder::RENEWAL ? 'Thank you. Your membership of '.config('app.name').' was renewed.' : 'Thank you. You are now a member of '.config('app.name').'.' !!}
Sign in with this email address to use your membership:
{{ route('reader') }}

You can stop the renewal there at any time.
@endif

Paid: {!! $order->total() !!} ({{ mb_strtolower($order->plan->label()) }}{{ $order->isGift() ? ' each' : '' }})
Order: {{ $order->uuid }}

Questions? {{ route('contact') }}
