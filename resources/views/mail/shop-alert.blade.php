Someone bought from your shop.

@foreach($order->items as $item)
{!! $item->label() !!}
@endforeach

Paid: {!! $order->total() !!}
{{ $order->oversold ? 'Careful: you do not have enough left for this order. Open it to see what to do.' : ($order->needs_delivery ? 'This order has to be sent by post.' : 'The buyer already has the download link. You need to do nothing.') }}

Open the order: {{ route('admin.shop.order', $order) }}
