{{-- "Tell me when it is back", for the sizes that are sold out ($gone, App\Services\Shop\BackInStock::soldOut). --}}
<details class="product-terms product-back"@if($errors->hasAny(['email', 'size'])) open @endif><summary>Tell me when it is back</summary>
    <form method="post" action="{{ route('shop.back.ask') }}">
        @csrf <input type="hidden" name="product" value="{{ $product->id }}"><input type="hidden" name="language" value="" data-language>
        @if($product->options)<label>Size<select name="size" required>@if(count($gone) > 1)<option value="">Choose</option>@endif @foreach($gone as $size)<option value="{{ $size }}" @selected(old('size') === $size)>{{ $size }}</option>@endforeach</select></label>@endif
        <label>Email address<input type="email" name="email" required maxlength="255" autocomplete="email" value="{{ old('email') }}"></label>
        <div class="hp" aria-hidden="true"><label>Leave empty<input name="website" tabindex="-1" autocomplete="off"></label></div>
        <p class="muted">{{ \App\Models\ShopRestockWish::CONSENT }} First we send you a link to confirm your address. <a href="{{ route('privacy') }}#shop">Privacy</a></p>
        <button class="save-later">Tell me</button>
    </form>
</details>
