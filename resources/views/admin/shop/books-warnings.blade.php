{{-- Products that earn too little. Names no price: the owner alone chooses them. --}}
@php($percent = fn (int $of) => ($of < 0 ? '−' : '').rtrim(rtrim(number_format(intdiv(abs($of), 100)).'.'.str_pad((string) (abs($of) % 100), 2, '0', STR_PAD_LEFT), '0'), '.').'%')
<ul class="plain-list">
@foreach($warnings as $id => $w)
<li>@if($link ?? true)<strong>{{ $w['name'] }}</strong> earns too little. @else<strong>This product earns too little.</strong> @endif
    @if($w['margin'] !== null){{ $w['margin'] < 0 ? 'It lost money' : $percent($w['margin']).' was left' }} in the last {{ \App\Services\Shop\Finance\Margins::DAYS }} days{{ $w['margin'] < 0 ? ' ('.$percent($w['margin']).')' : '' }}. @endif
    @foreach($w['today'] as $code => $now)One piece sells for {{ \App\Support\Money::label($now['price'], $code) }} and cost you {{ \App\Support\Money::label($now['cost'], $code) }}: {{ $percent($now['margin']) }} is left, before tax, fees and delivery. @endforeach
    @if($w['lowest'] !== null)Your lowest is {{ $percent($w['lowest']) }}.@endif</li>
@endforeach
</ul>
