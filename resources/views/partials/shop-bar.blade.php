{{-- The owner's bar at the top of every shop page (App\Services\Shop\Contents). A colleague who looks at a draft is told so. --}}
@if(request()->attributes->has(\App\Services\Shop\Contents::TRYING))<div class="shop-notice shop-notice-draft" role="status"><p class="wrap">Only you and your colleagues see this page. It shows your draft. <a href="{{ route('admin.shop.content.edit', array_key_first(request()->attributes->get(\App\Services\Shop\Contents::TRYING))) }}">Back to your draft</a></p></div>@endif
@if($bar = app(\App\Services\Shop\Contents::class)->bar())
<div class="shop-notice" role="region" aria-label="Shop announcement"><p class="wrap">@if($bar['url'])<a href="{{ $bar['url'] }}">{{ $bar['text'] }}</a>@else{{ $bar['text'] }}@endif</p></div>
@endif
