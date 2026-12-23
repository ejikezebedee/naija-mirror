{!! $order->gift['from'] !!} gave you a membership of {!! config('app.name') !!}: {{ mb_strtolower($gift->plan->label()) }}, already paid for.
@if($order->gift['note'] !== '')

Their message:
{!! $order->gift['note'] !!}
@endif

Start your membership:
{{ $link }}

The link works once and until {{ $gift->expires_at->format('j F Y') }}. You will not be charged, and it does not renew.
If you were not expecting this, you can ignore this email.
