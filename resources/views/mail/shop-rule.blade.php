{!! $title !!}
@if($body)

{!! $body !!}
@endif

Look: {{ $url }}

Your rule “{!! $rule !!}” sent this. Change it or turn it off: {{ route('admin.shop.rules') }}
