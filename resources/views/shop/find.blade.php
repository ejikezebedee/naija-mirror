{{-- Search, filters and order of the shop (App\Services\Shop\ShopFinder). A plain form, so it works without scripts and its
     address can be shared. A filter that would change nothing is not shown. --}}
@php($filters = collect(['collection' => 'Collection', 'size' => 'Size', 'colour' => 'Colour', 'brand' => 'Brand', 'for' => 'For whom', 'material' => 'Material', 'stars' => 'Reviews', 'to' => 'Send it to'])->filter(fn (string $l, string $f) => $finder->offers($f)))
<form class="shop-find" method="get" action="{{ route('shop') }}" role="search" aria-label="Search the shop">
    @isset($asked['type'])<input type="hidden" name="type" value="{{ $asked['type'] }}">@endisset
    <div class="shop-find-words">
        <label class="sr-only" for="shop-q">Search the shop</label>
        <input id="shop-q" type="search"@if(\App\Support\ShopSwitch::Suggest->isOn()) data-suggest="{{ route('shop.suggest') }}" @endif name="q" value="{{ $asked['q'] ?? '' }}" maxlength="100" placeholder="Search the shop">
        <button class="button">Search</button>
    </div>
    <details @if(array_diff_key($asked, ['q' => 1, 'type' => 1])) open @endif>
        <summary>Filter and sort</summary>
        <div class="shop-find-more">
            @foreach($filters as $filter => $label)
                <label>{{ $label }}
                    <select name="{{ $filter }}"@if($filter === 'to') autocomplete="country" @endif><option value="">Any</option>@foreach($finder->choices[$filter] as $value => $text)<option value="{{ $value }}"{{ ($asked[$filter] ?? null) === (string) $value ? ' selected' : '' }}>{{ $text }}</option>@endforeach</select></label>
            @endforeach
            <label>Sort by
                <select name="sort"><option value="">Our order</option>@foreach($finder->choices['sort'] as $value => $text)@continue(str_starts_with($value, 'price') && $currencies === [])<option value="{{ $value }}"{{ ($asked['sort'] ?? null) === $value ? ' selected' : '' }}>{{ $text }}</option>@endforeach</select></label>
            @if($currencies !== [])
                <fieldset class="shop-find-price"><legend>Price</legend>
                    <select name="in" aria-label="Currency">@foreach($finder->choices['in'] as $code => $sign)<option value="{{ $code }}"{{ ($asked['in'] ?? null) === $code ? ' selected' : '' }}>{{ $sign }}</option>@endforeach</select>
                    <input name="min" inputmode="decimal" maxlength="12" value="{{ $asked['min'] ?? '' }}" placeholder="From" aria-label="Lowest price">
                    <input name="max" inputmode="decimal" maxlength="12" value="{{ $asked['max'] ?? '' }}" placeholder="To" aria-label="Highest price">
                </fieldset>
            @endif
            <label class="shop-find-tick"><input type="checkbox" name="available" value="1" @checked(isset($asked['available']))> Only what I can buy now</label>
            @if($finder->offers('offer'))<label class="shop-find-tick"><input type="checkbox" name="offer" value="1" @checked(isset($asked['offer']))> Only what is on offer</label>@endif
            <button class="button">Show</button>
        </div>
    </details>
</form>
