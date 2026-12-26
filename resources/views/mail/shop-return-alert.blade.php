{!! $about !!}

Return: {{ $return->number }}
Order: {{ $return->order->number() }}

Open it: {{ route('admin.shop.returns.show', $return) }}
