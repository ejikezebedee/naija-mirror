{{-- The buyer's currency. network.css then shows only the prices in it ([data-price-in]); site.js remembers the choice.
     $currencies = the ones on offer, dollars first; $name = form field, or a plain name where nothing is sent;
     $shown = the currency this page was asked in, which then wins over the remembered one. --}}
@if(count($currencies) > 1)
<fieldset class="plan-choice currency-choice" @isset($shown) data-currency-asked="{{ $shown }}" @endisset><legend>Your currency</legend>
    @foreach($currencies as $code)
        <label><input type="radio" name="{{ $name }}" value="{{ $code }}" data-currency @checked(old('currency', $shown ?? $currencies[0]) === $code)> <span>{{ \App\Support\Money::WORLD[$code] }} ({{ \App\Support\Money::CURRENCIES[$code] }})</span></label>
    @endforeach
</fieldset>
@elseif($currencies !== [])<input type="hidden" name="{{ $name }}" value="{{ $currencies[0] }}">@endif
