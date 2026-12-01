{{-- Required: $budget, $released, $spent (int|null). Bars are inline SVG (no inline styles under the CSP). --}}
@php($A = \App\Support\Accountability::class)
@php($max = max((int) $budget, (int) $released, (int) $spent, 1))
<dl class="acc-money">
    @foreach(['Budgeted' => $budget, 'Released' => $released, 'Spent' => $spent] as $label => $amount)
        <div>
            <dt>{{ $label }}</dt>
            <dd><span>{{ $A::naira($amount) }}</span>
                @if($amount !== null)<svg width="200" height="10" viewBox="0 0 200 10" aria-hidden="true"><rect class="acc-bar-bg" width="200" height="10" rx="2"/><rect class="acc-bar" width="{{ max(1, (int) round(200 * $amount / $max)) }}" height="10" rx="2"/></svg>
                    @if($label !== 'Budgeted' && ($pct = $A::percent($amount, $budget)) !== null)<small>{{ $pct }}% of budget</small>@endif
                @endif
            </dd>
        </div>
    @endforeach
</dl>
