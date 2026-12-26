{{-- Under the search field while somebody types (shop.js). Every line is a real address, so it can be opened in a new tab. --}}
<ul role="listbox" aria-label="Suggestions" data-found="{{ $found->count() }}">
@foreach($first as $one)<li role="option" aria-selected="false" class="suggest-words"><a href="{{ route('shop', ['q' => $one]) }}" tabindex="-1" translate="no">{{ $one }}</a></li>@endforeach
@foreach($collections as $one)<li role="option" aria-selected="false" class="suggest-words"><a href="{{ $one->url() }}" tabindex="-1">Collection: {{ $one->name }}</a></li>@endforeach
@foreach($found->take(6) as $product)<li role="option" aria-selected="false"><a href="{{ $product->url() }}" tabindex="-1">
    @if($product->media?->isPublic())<img src="{{ $product->media->url(480) }}" width="48" height="48" alt="">@else<span class="product-blank"></span>@endif
    <span>{{ $product->name }}<small class="product-price">@include('partials.product-price')</small></span></a></li>@endforeach
@if($found->count() > 6)<li role="option" aria-selected="false" class="suggest-words"><a href="{{ route('shop', ['q' => $words]) }}" tabindex="-1">Show all {{ $found->count() }} products</a></li>@endif
</ul>
@if($words !== '' && $found->isEmpty() && $collections->isEmpty())<p>Nothing in the shop fits what you asked for.</p>@endif
