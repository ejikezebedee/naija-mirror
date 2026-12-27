{{-- A signed-in customer's wish list. --}}
@php($wishes = \App\Models\ShopWish::query()->with('product')->where('email_hash', session('reader_hash'))->latest('id')->get())
@if($wishes->isNotEmpty())
    <h2 id="wishes">My wish list</h2>
    <ul class="account-list">
    @foreach($wishes as $wish)
        @php($shown = $wish->product?->published && $wish->product->state() !== \App\Models\Product::SOLD_OUT)
        <li>@if($wish->product?->published)<a href="{{ $wish->product->url() }}" translate="no">{{ $wish->product->name }}</a>@else<span translate="no">{{ $wish->product?->name }}</span>@endif
            @unless($shown)<span class="muted">Not on sale now</span>@endunless
            <form method="post" action="{{ route('reader.wish.delete', $wish->product_id) }}">@csrf @method('DELETE')<button class="plain">Take it off<span class="sr-only" translate="no">: {{ $wish->product?->name }}</span></button></form></li>
    @endforeach
    </ul>
@endif
