Order {{ $order->number() }}, {!! $order->total() !!}

{!! $what !!}

Open the order: {{ route('admin.shop.order', $order) }}
All payments: {{ route('admin.shop.payments') }}
