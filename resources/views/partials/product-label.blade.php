{{-- What must stand beside a product before somebody buys it, only as far as the owner filled it in. $label = ProductLabel. --}}
@php($company = fn (\App\Models\ShopMaker $m) => e($m->name).'<br>'.nl2br(e($m->address)).'<br>')
<dl class="product-specs product-label">
    @foreach($label->fibres ?? [] as $part)<div><dt>{{ $part['part'] ?? 'Made of' }}</dt><dd>@foreach($part['fibres'] as $fibre)<span class="fibre"><span>{{ $fibre['percent'] }}%</span> <span>{{ $fibre['name'] }}</span></span>@endforeach</dd></div>@endforeach
    @if($label->animal_parts)<div><dt>Also in it</dt><dd>Contains non-textile parts of animal origin</dd></div>@endif
    @if($label->care)<div><dt>Washing and care</dt><dd><ul>@foreach(\App\Services\Shop\Legal\Care::words($label->care) as $words)<li>{{ $words }}</li>@endforeach</ul></dd></div>@endif
    @foreach(['Manufacturer' => $label->maker, 'Responsible in the European Union' => $label->maker?->isInEu() ? null : $label->responsible] as $title => $one)@if($one)<div><dt>{{ $title }}</dt><dd translate="no">{!! $company($one) !!}{{ $one->countryName() }}<br>@if(str_starts_with($one->contact, 'https://'))<a href="{{ $one->contact }}" rel="noopener nofollow">{{ $one->contact }}</a>@else<a href="mailto:{{ $one->contact }}">{{ $one->contact }}</a>@endif</dd></div>@endif @endforeach
    @if($label->identifier)<div><dt>Product number</dt><dd translate="no">{{ $label->identifier }}</dd></div>@endif
    @if($label->warnings || $label->warnings_de)<div class="product-warnings"><dt>Safety information</dt><dd>@if($label->warnings)<p>{!! nl2br(e($label->warnings)) !!}</p>@endif @if($label->warnings_de)<p lang="de" translate="no">{!! nl2br(e($label->warnings_de)) !!}</p>@endif</dd></div>@endif
    @if($label->countries)<div><dt>Delivery</dt><dd>@include('partials.product-countries', ['where' => $label->countries])</dd></div>@endif
</dl>
