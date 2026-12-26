Here is your {{ strtolower($paper->label()) }}{{ $paper->number ? ' '.$paper->number : '' }} for order {{ $paper->order->number() }}.

Open your order. It is under “Your papers”:
{{ route('shop.order', $paper->order->uuid) }}

Keep this link to yourself: whoever has it can open your order. If the page asks you to sign in, use this email address.

Questions? {{ route('contact') }}
