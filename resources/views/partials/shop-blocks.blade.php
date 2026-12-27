{{-- What the office wrote for this place. $blocks = App\Services\Shop\Contents::blocks(); $currencies = the choices of this page; $choose = this page has no currency choice of its own. --}}
@foreach($blocks as $n => $block)
@switch($block['kind'])
@case('banner')
<section class="shop-banner shop-block"><h2>{{ $block['heading'] ?? '' }}</h2>@isset($block['text'])<p>{!! nl2br(e($block['text'])) !!}</p>@endisset
    @if($block['url'])<a class="button" href="{{ $block['url'] }}">{{ $block['label'] ?? 'Have a look' }}</a>@endif</section>
@break
@case('picture')
<figure class="shop-block shop-block-picture">{!! \App\Services\Content\Renderers\MediaImageRenderer::picture($block['picture'], $block['alt'] ?? '') !!}@isset($block['text'])<figcaption>{!! nl2br(e($block['text'])) !!}</figcaption>@endisset</figure>
@break
@case('question')
<div class="shop-block shop-questions"><details><summary>{{ $block['heading'] ?? '' }}</summary><p>{!! nl2br(e($block['text'] ?? '')) !!}</p></details></div>
@break
@case('text')
<section class="shop-block shop-text">@isset($block['heading'])<h2>{{ $block['heading'] }}</h2>@endisset @isset($block['text'])<p>{!! nl2br(e($block['text'])) !!}</p>@endisset</section>
@break
@default
<section class="shop-row shop-block price-choice">@isset($block['heading'])<h2>{{ $block['heading'] }}</h2>@endisset
    @if(($choose ?? false) && $blocks->takeUntil(fn ($b, $at) => $at === $n)->whereIn('kind', ['products', 'collection'])->isEmpty())@include('partials.currency-choice', ['name' => 'shown-currency'])@endif
    <div class="product-grid">@foreach($block['found'] as $product)@include('partials.product-card', ['level' => isset($block['heading']) ? 3 : 2, 'atOnce' => $loop->index < 2 && $n === $blocks->search(fn ($b) => isset($b['found']))])@endforeach</div></section>
@endswitch
@endforeach
