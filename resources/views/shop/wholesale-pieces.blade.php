{{-- How many pieces of each size. $product, $again = what an earlier order had. --}}
<fieldset class="piece-boxes"><legend translate="no">{{ $product->name }}</legend>
@isset($steps)<ul class="muted">@foreach($steps as $step)<li><span>From {{ $step->from_quantity }} {{ $step->from_quantity === 1 ? 'piece' : 'pieces' }}</span> <strong translate="no">{{ \App\Support\Money::label($step->unit_minor, $step->currency) }}</strong> <span>for each</span></li>@endforeach</ul>@endisset
@foreach(\App\Services\Shop\Wholesale\Pieces::sizes($product) as $size)
@php($key = \App\Services\Shop\Wholesale\Pieces::key($size))
@php($left = $product->room($product->options ? $size : null)['now'])
<label>@if($size === '')<span>Pieces</span>@else<span translate="no">{{ $size }}</span>@endif<input type="number" inputmode="numeric" min="0" max="{{ min($left, \App\Services\Shop\Wholesale\Pieces::MOST) }}" name="pieces[{{ $product->id }}][{{ $key }}]" value="{{ old('pieces.'.$product->id.'.'.$key, $again[$product->id][$key] ?? '') }}" @disabled($left === 0)>@if($left === 0)<small>Sold out</small>@elseif($left < \App\Models\Product::PLENTY)<small>{{ $left }} left</small>@endif</label>
@endforeach
</fieldset>
