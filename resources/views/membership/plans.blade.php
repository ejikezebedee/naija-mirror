{{-- The plan choice. network.css shows only the prices in the chosen currency; a browser that cannot do that shows them
     all, which is still right. data-prices lets site.js show the total of a gift as it is typed. --}}
@php($plans = \App\Support\Members::plans())
@php($currencies = \App\Support\Members::currencies())
@php($money = \App\Support\Money::CURRENCIES)
<div class="price-choice">
@if(count($currencies) > 1)
<fieldset class="plan-choice currency-choice"><legend>Your currency</legend>
    @foreach($currencies as $code)
        <label><input type="radio" name="currency" value="{{ $code }}" required @checked(old('currency', $currencies[0]) === $code)> <span>{{ \App\Support\Money::WORLD[$code] }} ({{ $money[$code] }})</span></label>
    @endforeach
</fieldset>
@endif
<fieldset class="plan-choice"><legend>{{ $legend }}</legend>
    @foreach($plans as $value => $label)
        @php($plan = \App\Enums\MembershipPlan::from($value))
        @php($prices = collect($currencies)->mapWithKeys(fn ($c) => [$c => ['sign' => $money[$c], 'minor' => \App\Support\Members::price($plan, $c), 'charge' => \App\Support\Members::chargeCurrency($c)]]))
        <label><input type="radio" name="plan" value="{{ $value }}" required data-prices="{{ $prices->toJson() }}" @checked(old('plan', array_key_first($plans)) === $value)>
            <span><strong>{{ $plan->label() }}</strong> @foreach($currencies as $code)<span data-price-in="{{ $code }}">{{ ucfirst(\App\Support\Members::priceLabel($plan, $code)) }}</span> @endforeach</span></label>
    @endforeach
</fieldset>
@foreach($currencies as $code)
    @php($charge = \App\Support\Members::chargeCurrency($code))
    @if($charge !== $code)<p class="muted" data-price-in="{{ $code }}">{{ \App\Support\Money::WORLD[$code] }}: you are charged in {{ $charge === 'USD' ? 'US dollars' : 'naira' }}, {{ collect($plans)->keys()->map(fn ($p) => \App\Support\Money::label(\App\Support\Members::price(\App\Enums\MembershipPlan::from($p), $charge), $charge).' '.\App\Enums\MembershipPlan::from($p)->per())->join(' or ') }}. Your bank changes the amount at its own rate.</p>@endif
@endforeach
</div>
