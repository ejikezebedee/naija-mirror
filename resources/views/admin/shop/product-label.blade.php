@extends('layouts.admin')
@section('title', 'Labels and safety: '.$product->name)
@section('content')
@php($say = fn (string $key) => $errors->first($key))
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop') }}">Shop</a> / <a href="{{ route('admin.shop.edit', $product) }}">{{ $product->name }}</a></div><h1>Labels and safety</h1><p>Copy this from the label of the product or ask your supplier. Buyers see only what you fill in.</p></div></div>
@if($label->exists && $label->lacksForEu() !== [])<div class="notice">Buyers in the European Union must also read: {{ implode('; ', $label->lacksForEu()) }}.</div>@endif
<form method="post" action="{{ route('admin.shop.label.update', $product) }}">@csrf @method('PUT')
<section class="panel"><h2>Sizes</h2>
    <label>Size table<select name="size_chart_id"><option value="">None</option>@foreach($charts as $chart)<option value="{{ $chart->id }}" @selected((int) old('size_chart_id', $label->size_chart_id) === $chart->id)>{{ $chart->name }}</option>@endforeach</select></label>
    @if($label->chart && $label->chart->lacks($product) !== [])<p class="notice">These sizes of the product are not in the table: {{ implode(', ', $label->chart->lacks($product)) }}.</p>@endif
    <p><a href="{{ route('admin.shop.sizes') }}">Add or change size tables</a></p>
</section>
<section class="panel"><h2>What it is made of</h2>
    <p class="muted">The names are the ones the European Union allows on textiles. Each product, or each part of it, adds up to 100%. Name a part only when the parts are different, like “Front” and “Sleeves”.</p>
    @if($say('fibres'))<p class="error" role="alert">{{ $say('fibres') }}</p>@endif
    @for($i = 0; $i < max(4, min(28, count($rows)) + 2); $i++)
    @php($row = $rows[$i] ?? [])
    <div class="field-pair"><label>Fibre {{ $i + 1 }}<select name="fibres[{{ $i }}][name]"><option value="">None</option>@foreach(\App\Services\Shop\Legal\Fibres::NAMES as $name)<option @selected(($row['name'] ?? '') === $name)>{{ $name }}</option>@endforeach</select></label>
    <label>Percent<input name="fibres[{{ $i }}][percent]" inputmode="decimal" maxlength="6" autocomplete="off" value="{{ $row['percent'] ?? '' }}"></label>
    <label>Part (optional)<input name="fibres[{{ $i }}][part]" maxlength="40" value="{{ $row['part'] ?? '' }}"></label></div>
    @endfor
    <label class="check"><input type="checkbox" name="animal_parts" value="1" @checked(old('_token') ? old('animal_parts') : $label->animal_parts)> A part of it comes from an animal and is not cloth, like a leather patch or a horn button</label>
</section>
<section class="panel"><h2>Washing and care</h2>
    <div class="field-pair">@foreach(\App\Services\Shop\Legal\Care::CHOICES as $what => [$title, $choices])<label>{{ $title }}<select name="care[{{ $what }}]"><option value="">Not entered</option>@foreach($choices as $key => $words)<option value="{{ $key }}" @selected((string) old('care.'.$what, $label->care[$what] ?? '') === (string) $key)>{{ $words }}</option>@endforeach</select></label>@endforeach</div>
</section>
<section class="panel"><h2>Who made it, and safety</h2>
    <label>Made by<select name="maker_id"><option value="">Not entered</option>@foreach($makers as $maker)<option value="{{ $maker->id }}" @selected((int) old('maker_id', $label->maker_id) === $maker->id)>{{ $maker->name }}, {{ $maker->countryName() }}</option>@endforeach</select></label>
    <label>Who answers for it in the European Union, when the maker is not there<select name="responsible_id"><option value="">Not entered</option>@foreach($makers->filter->isInEu() as $maker)<option value="{{ $maker->id }}" @selected((int) old('responsible_id', $label->responsible_id) === $maker->id)>{{ $maker->name }}, {{ $maker->countryName() }}</option>@endforeach</select></label>
    @if($say('responsible_id'))<p class="error" role="alert">{{ $say('responsible_id') }}</p>@endif
    <p><a href="{{ route('admin.shop.makers') }}">Add or change companies</a></p>
    <label>Type, batch or model number on the product<input name="identifier" maxlength="120" value="{{ old('identifier', $label->identifier) }}"></label>
    <label>Safety information in English<textarea name="warnings" rows="3" maxlength="3000">{{ old('warnings', $label->warnings) }}</textarea></label>
    <label>The same in German. Buyers in Germany must read it in German<textarea name="warnings_de" rows="3" maxlength="3000" lang="de">{{ old('warnings_de', $label->warnings_de) }}</textarea></label>
    <label class="check"><input type="checkbox" name="no_warnings" value="1" @checked(old('_token') ? old('no_warnings') : $label->no_warnings)> I checked it: this product needs no safety information</label>
    @if($say('no_warnings'))<p class="error" role="alert">{{ $say('no_warnings') }}</p>@endif
</section>
<section class="panel"><h2>Reduced price</h2>
    <label class="check"><input type="checkbox" name="show_reduced" value="1" @checked(old('_token') ? old('show_reduced') : $label->show_reduced)> Tell buyers when I made the price lower</label>
    <p class="muted">They then read the lowest price of the 30 days before, as the law in the European Union asks. The site takes it from the prices this product really had, and stops after 30 days.</p>
    @if($prices !== [])<ul>@foreach($prices as $line)<li>{{ $line }}</li>@endforeach</ul>@endif
</section>
<section class="panel"><h2>Where you send it</h2>
    @php($send = old('send', $label->countries === null ? 'all' : ($label->countries['only'] ? 'only' : 'not')))
    <label>Send this product<select name="send">@foreach(['all' => 'Everywhere the shop delivers', 'only' => 'Only to these countries', 'not' => 'Everywhere, but not to these countries'] as $key => $words)<option value="{{ $key }}" @selected($send === $key)>{{ $words }}</option>@endforeach</select></label>
    <label>Countries, with commas between them. “EU” means the whole European Union<textarea name="countries" rows="2" maxlength="4000">{{ old('countries', $places) }}</textarea></label>
    @if($say('countries'))<p class="error" role="alert">{{ $say('countries') }}</p>@endif
</section>
<button class="primary">Save</button>
</form>
@endsection
