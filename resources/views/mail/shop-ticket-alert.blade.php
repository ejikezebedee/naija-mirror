{!! $about !!}

Message: {{ $ticket->number }}
@if($ticket->order)
Order: {{ $ticket->order->number() }}
@endif

Open it: {{ route('admin.shop.tickets.show', $ticket) }}
