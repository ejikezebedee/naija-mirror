{{-- What happened lately, read from the buyer's own orders. App\Services\Shop\CustomerNews. --}}
@php($news = \App\Services\Shop\CustomerNews::of(session('reader_hash')))
@if($news->isNotEmpty())
    <h2 id="news">What is new</h2>
    <ul class="account-list">@foreach($news as $one)<li><a href="{{ $one['url'] }}">{{ $one['text'] }}</a><span class="muted"><span>{{ $one['about'] }}</span>, <span>{{ $one['on']->format('j F Y') }}</span></span></li>@endforeach</ul>
@endif
