{{-- The owner's size table ($chart), or the short guide typed on the product's page. Inches and centimetres are the same number twice. --}}
<details class="size-guide"><summary>Size guide</summary>
@if($chart)
    <div class="size-scroll" tabindex="0" role="region" aria-label="Size guide">
    <table>
        <caption>{{ $chart->measured === 'body' ? 'Measured on the body' : 'Measured on the T-shirt, lying flat' }}</caption>
        <thead><tr><th scope="col">Size</th>@foreach($chart->columns as $column)<th scope="col">{{ $column['name'] }}</th>@endforeach</tr></thead>
        <tbody>@foreach($chart->sizes as $row)<tr><th scope="row">{{ $row['size'] }}</th>@foreach($row['cells'] as $i => $cell)@php($unit = $chart->columns[$i]['unit'])<td>@if($unit === null){{ $cell }}@elseif($both = \App\Services\Shop\Legal\SizeTable::both($cell, $unit)){{ $both[0] }} <span class="muted">{{ $both[1] }}</span>@endif</td>@endforeach</tr>@endforeach</tbody>
    </table>
    </div>
    @if($chart->note)<p>{{ $chart->note }}</p>@endif
    <p>{{ $chart->measured === 'body' ? 'Measure yourself and pick the size closest to it.' : 'Lay a T-shirt that fits you flat and measure it, then pick the size closest to it.' }}</p>
@else
    <table>
        <thead><tr><th scope="col">Size</th><th scope="col">Width across the chest</th><th scope="col">Length</th></tr></thead>
        <tbody>@foreach($product->size_guide as $size => $measures)<tr><th scope="row">{{ $size }}</th>@foreach($measures as $cm)<td>{{ $cm }} cm <span class="muted">{{ round($cm / 2.54, 1) }} in</span></td>@endforeach</tr>@endforeach</tbody>
    </table>
    <p>Lay a T-shirt that fits you flat and measure it, then pick the size closest to it.</p>
@endif
</details>
