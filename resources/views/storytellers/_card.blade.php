{{-- One story in a list. Without a photograph its title stands under the moon. Expects $item. --}}
<article class="tale{{ $item->photo() ? '' : ' tale-words' }}">
    @if($item->photo()){!! \App\Services\Content\Renderers\MediaImageRenderer::picture($item->photo(), '', '(min-width: 1000px) 400px, (min-width: 700px) 50vw, calc(100vw - 32px)') !!}@endif
    <span class="tale-kind">{{ $item->kindLabel() }}</span>
    <h3 dir="auto"><a href="{{ $item->url() }}">{{ $item->title }}</a></h3>
    <p class="tale-by">Told by <strong>{{ $item->teller() }}</strong>@if($item->tellerPlace() !== ''), {{ $item->tellerPlace() }}@endif</p>
</article>
