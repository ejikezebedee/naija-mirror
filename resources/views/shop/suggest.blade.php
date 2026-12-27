{{-- Under the search field while somebody types (shop.js). Every line is a real address, so it can be opened in a new tab. The link itself is the option: an option may hold nothing that can be pressed. --}}
<ul role="listbox" aria-label="Suggestions" data-found="{{ $found->count() }}">
@foreach($first as $one)<li role="presentation" class="suggest-words"><a role="option" aria-selected="false" href="{{ route('shop', ['q' => $one]) }}" tabindex="-1" translate="no">{{ $one }}</a></li>@endforeach
@foreach($collections as $one)<li role="presentation" class="suggest-words"><a role="option" aria-selected="false" href="{{ $one->url() }}" tabindex="-1"><span>Collection:</span> <span translate="no">{{ $one->name }}</span></a></li>@endforeach
@foreach($found->take(6) as $product)<li role="presentation"><a role="option" aria-selected="false" href="{{ $product->url() }}" tabindex="-1">
    @if($product->media?->isPublic())<img src="{{ $product->media->url(480) }}" width="48" height="48" alt="">@else<span class="product-blank"></span>@endif
    <span><span translate="no">{{ $product->name }}</span><small class="product-price">@include('partials.product-price')</small></span></a></li>@endforeach
@if($found->count() > 6)<li role="presentation" class="suggest-words"><a role="option" aria-selected="false" href="{{ route('shop', ['q' => $words]) }}" tabindex="-1">Show all {{ $found->count() }} products</a></li>@endif
</ul>
@if($words !== '' && $found->isEmpty() && $collections->isEmpty())<p>Nothing in the shop fits what you asked for.</p>@endif
