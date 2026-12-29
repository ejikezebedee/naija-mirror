{{-- The running headlines (App\Services\HomePage rule 7), from right to left as on television. Without the script, or for a
     reader who asked the device for less movement, it is a still line that scrolls sideways. site.js makes it run. --}}
<section class="ticker" aria-labelledby="ticker-title" data-ticker data-area="Home: Headline news">
    <h2 id="ticker-title">Headline news</h2>
    <div class="ticker-window">
        <ul>
            @foreach($headlines as $item)
                <li><a href="{{ $item->url() }}"><b>{{ $item->kind === \App\Enums\ArticleKind::Opinion ? 'Opinion' : $item->category->name }}</b> {{ $item->title }} @include('partials.transfer-sign', ['status' => $item->transferSign()])</a></li>
            @endforeach
        </ul>
    </div>
    <button type="button" data-ticker-pause hidden><span>Pause</span><span>Play</span></button>
</section>
