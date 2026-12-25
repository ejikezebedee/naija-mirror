{!! '<'.'?xml version="1.0" encoding="UTF-8"?>' !!}
<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0"><channel>
<title>{{ config('app.name') }} shop</title><link>{{ route('shop') }}</link><description>Products of {{ config('app.name') }}</description>
@foreach($lines as $line)
<item>@foreach($line as $name => $value)<g:{{ $name }}>{{ $value }}</g:{{ $name }}>@endforeach</item>
@endforeach
</channel></rss>
