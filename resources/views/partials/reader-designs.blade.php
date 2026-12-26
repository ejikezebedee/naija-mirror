{{-- A customer's own T-shirt designs. They go on in the studio of the product. --}}
@if(\App\Support\Tables::ready('designs'))
@php($designs = \App\Models\Design::query()->with('product')->where('owner', 'r'.session('reader_hash'))->orderByDesc('updated_at')->limit(30)->get())
@if($designs->isNotEmpty())
    <h2 id="designs">My designs</h2>
    <ul class="account-list">@foreach($designs as $d)
        @php($open = $d->product?->published && $d->product->hasStudio() && \App\Support\Shop::enabled())
        <li>@if($open)<a href="{{ route('shop.design', $d->product->slug) }}" translate="no">{{ $d->name }}</a>@else<span translate="no">{{ $d->name }}</span>@endif
        <span class="muted"><span>{{ $d->updated_at->format('j F Y') }}</span>@if($d->product), <span translate="no">{{ $d->product->name }}</span>@endif</span></li>@endforeach</ul>
@endif
@endif
