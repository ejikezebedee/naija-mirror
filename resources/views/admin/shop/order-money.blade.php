{{-- The papers of an order and what is left of it. --}}
@if(\App\Services\Shop\Finance\Documents::ready() && $order->paid_at && auth()->user()->canAccess('shop.papers'))
@php($papers = app(\App\Services\Shop\Finance\Documents::class)->of($order))
@php($why = app(\App\Services\Shop\Finance\Documents::class)->why($order))
@if($papers->isNotEmpty() || (\App\Services\Shop\Finance\Documents::isOn() && $order->provider !== 'practice' && $order->amount_minor > 0))
<div class="panel"><h2>Receipts and invoices</h2>
    @error('invoice')<p class="notice" role="alert">{{ $message }}</p>@enderror
    <ul class="plain-list">@foreach($papers as $d)<li>@if($d->isGone()){{ $d->label() }} {{ $d->number }}, {{ $d->amount() }} (its time is over)@else<a class="plain-link" href="{{ route('admin.shop.papers.show', $d) }}">{{ $d->label() }} {{ $d->number }}</a>, {{ $d->amount() }}, {{ $d->issued_on->format('j M Y') }}@endif</li>@endforeach</ul>
    @if(! $papers->contains('kind', \App\Models\ShopDocument::INVOICE) && \App\Services\Shop\Finance\Documents::isOn())
        @if($why !== null)<p class="muted">No invoice. {{ $why }}@can('shop.settings') <a class="plain-link" href="{{ route('admin.shop.seller') }}">Your details for invoices</a>@endcan</p>
        @elsecan('shop.books-write')<form method="post" action="{{ route('admin.shop.order.invoice', $order) }}">@csrf<button>Make an invoice for this order</button></form>@endif
    @endif
</div>
@endif
@endif
@if(\App\Services\Shop\Finance\Books::isOn() && $order->paid_at && $order->provider !== 'practice' && auth()->user()->canAccess('shop.books'))
@php($left = app(\App\Services\Shop\Finance\Profit::class)->of(\App\Models\ShopOrder::query()->whereKey($order->id)->get())[$order->id] ?? null)
<div class="panel"><h2>What is left of this order</h2>
@if($left === null || $left['by'] === [])<p>Not in the books yet. The site writes it down every hour.</p>
@else
    @foreach($left['by'] as $code => $of)<table><caption>{{ \App\Support\Money::WORLD[$code] ?? $code }}</caption><tbody>
        @foreach(['net' => 'Net sales', 'goods' => 'What the products cost you', 'selling' => 'Fees, carrier and commissions'] as $key => $name)<tr><th scope="row">{{ $name }}</th><td>{{ \App\Support\Money::signed($of[$key], $code) }}</td></tr>@endforeach
        <tr><th scope="row">Left</th><td><strong>{{ $left['gap'] ? 'Not known' : (count($left['by']) > 1 ? 'In two currencies' : \App\Support\Money::signed($of['left'], $code)) }}</strong></td></tr></tbody></table>@endforeach
    @if($left['gap'])<p><a class="plain-link" href="{{ route('admin.shop.books.missing') }}">Write down what is missing</a></p>@endif
@endif
</div>
@endif
