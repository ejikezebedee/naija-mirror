@switch($what)
@case('got')
We got your message to our shop. A person reads it and answers you by email.

Read it or add something here:
@break
@case('solved')
We think this is done. Was this solved? Tell us with one click:
@break
@default
{!! $answer !!}

Answer us here:
@endswitch
{{ route('shop.ticket', $ticket->uuid) }}

Please do not answer this email. Nobody reads that mailbox.
Keep this link to yourself: whoever has it can read your messages.

Message: {{ $ticket->number }}
@if($ticket->order)
Order: {{ $ticket->order->number() }}
@endif
@if($what === 'got')

You did not write to us? Then somebody typed your address by mistake. You do not have to do anything.
@endif
