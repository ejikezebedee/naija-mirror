@extends('layouts.admin')
@section('title', $zone['name'] ?? 'A new zone')
@section('content')
@php([$money, $load, $states] = [\App\Support\Money::class, \App\Services\Shop\Shipping\Load::class, \App\Services\Shop\Shipping\States::ALL])
@php($methods = array_values(old('methods', $zone['methods'] ?? [])))
@php([$in, $of] = [old('countries', old('_token') ? [] : ($zone['countries'] ?? [])), old('states', old('_token') ? [] : ($zone['states'] ?? []))])
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop') }}">Shop</a> / <a href="{{ route('admin.shop.delivery') }}">Delivery</a></div><h1>{{ $zone['name'] ?? 'A new zone' }}</h1></div></div>
<form method="post" action="{{ $zone === null ? route('admin.shop.delivery.zone.store') : route('admin.shop.delivery.zone.update', $zone['id']) }}">@csrf @if($zone !== null) @method('PUT') @endif
<section class="panel"><h2>Which places</h2>
    <label>Name of the zone. Buyers read “Delivery to …”<input name="name" required maxlength="60" value="{{ old('name', $zone['name'] ?? '') }}"></label>
    @error('countries')<p class="error">{{ $message }}</p>@enderror
    <details @if($in !== []) open @endif><summary>Countries{{ $in !== [] ? ' ('.count($in).')' : '' }}</summary><div class="place-list">@foreach($countries as $code => $name)<label class="check"><input type="checkbox" name="countries[]" value="{{ $code }}" @checked(in_array($code, $in, true)) @disabled(isset($taken[$code]))> {{ $name }}@isset($taken[$code]) <span class="muted">(in {{ $taken[$code] }})</span>@endisset</label>@endforeach</div></details>
    <details @if($of !== []) open @endif><summary>States of Nigeria{{ $of !== [] ? ' ('.count($of).')' : '' }}</summary><div class="place-list">@foreach($states as $code => $name)<label class="check"><input type="checkbox" name="states[]" value="{{ $code }}" @checked(in_array($code, $of, true)) @disabled(isset($taken['states'][$code]))> {{ $name }}@isset($taken['states'][$code]) <span class="muted">(in {{ $taken['states'][$code] }})</span>@endisset</label>@endforeach</div></details>
    <p class="muted">A zone has countries or states of Nigeria, not both. Once a state has its own price, buyers in Nigeria must write their state.</p>
    <label class="check"><input type="checkbox" name="blocked" value="1" @checked(old('blocked', old('_token') ? false : ($zone['blocked'] ?? false)))> We do not deliver there</label>
</section>
<section class="panel"><h2>Ways to deliver, with your prices</h2>
    <p class="muted">The first one is the usual one there. A price is for the whole order, 0 = free. In a currency you leave empty it is not offered. Without “up to”, a price counts for every weight. To remove a way or a line, empty it.</p>
    @for($i = 0; $i < min(6, count($methods) + 1); $i++)
    @php([$m, $steps] = [$methods[$i] ?? [], array_values($methods[$i]['steps'] ?? [])])
    <fieldset class="stock-size zone-way"><legend>{{ $m['name'] ?? 'A new way' }}</legend><input type="hidden" name="methods[{{ $i }}][id]" value="{{ $m['id'] ?? '' }}">
        <div class="field-pair"><label>Name<input name="methods[{{ $i }}][name]" maxlength="80" value="{{ $m['name'] ?? '' }}"></label>
        <label>How long it takes, in your words (optional)<input name="methods[{{ $i }}][days]" maxlength="120" value="{{ $m['days'] ?? '' }}"></label></div>
        @for($n = 0; $n < min(10, count($steps) + ($i < count($methods) ? 1 : 3)); $n++)
        @php($upTo = $steps[$n]['up_to'] ?? null)
        <div class="price-boxes zone-step"><label>Up to (kg)<input inputmode="decimal" autocomplete="off" maxlength="9" name="methods[{{ $i }}][steps][{{ $n }}][up_to]" value="{{ is_int($upTo) ? $load::kilos($upTo) : $upTo }}"></label>
            @foreach($money::WORLD as $code => $currency)@php($kept = $steps[$n]['prices'][$code] ?? null)<label>{{ $currency }} ({{ $money::CURRENCIES[$code] }})<input type="text" inputmode="decimal" autocomplete="off" maxlength="20" name="methods[{{ $i }}][steps][{{ $n }}][prices][{{ $code }}]" value="{{ is_int($kept) ? number_format($kept / 100, 2, '.', '') : $kept }}"></label>@endforeach</div>
        @endfor
        <fieldset class="price-boxes"><legend>Free when the products cost this or more (optional)</legend>@foreach($money::WORLD as $code => $currency)@php($kept = $m['free_from'][$code] ?? null)<label>{{ $currency }} ({{ $money::CURRENCIES[$code] }})<input type="text" inputmode="decimal" autocomplete="off" maxlength="20" name="methods[{{ $i }}][free_from][{{ $code }}]" value="{{ is_int($kept) ? number_format($kept / 100, 2, '.', '') : $kept }}"></label>@endforeach</fieldset>
    </fieldset>
    @endfor
</section>
<button class="primary">Save</button>
</form>
@if($zone !== null)<form class="panel" method="post" action="{{ route('admin.shop.delivery.zone.destroy', $zone['id']) }}">@csrf @method('DELETE')<p>Without this zone, the usual prices count there again.</p><button>Take this zone away</button></form>@endif
@endsection
