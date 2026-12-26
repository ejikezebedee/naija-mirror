@extends('layouts.admin')
@section('title', 'Books')
@section('content')
@php($M = \App\Support\Money::class)
<div class="print-page">
<div class="admin-heading"><div><div class="kicker">@can('shop.manage')<a href="{{ route('admin.shop') }}">Shop</a>@else Shop @endcan</div><h1>Books</h1>
    <p>What came in, what it cost you and what is left, {{ $from->format('j F Y') }} to {{ $to->format('j F Y') }}. Each currency stands alone. Nothing is changed into another currency.</p></div></div>
@include('admin.shop.books-links')
@if($notBooked !== [])<div class="notice">{{ count($notBooked) }} paid {{ count($notBooked) === 1 ? 'order is' : 'orders are' }} not in the books yet. The site tries every hour. <a class="plain-link" href="{{ route('admin.shop.books.missing') }}">See which</a></div>@endif
@if($disputes->isNotEmpty())<div class="notice">A buyer’s bank questioned {{ $disputes->count() === 1 ? 'a payment' : $disputes->count().' payments' }}. The profit is not final until you <a class="plain-link" href="{{ route('admin.shop.books.missing') }}">write down how it ended</a>.</div>@endif
@if($warnings !== [])<section class="panel" aria-labelledby="books-low"><h2 id="books-low">Products that earn too little</h2>@include('admin.shop.books-warnings')<p><a class="plain-link" href="{{ route('admin.shop.books.profit') }}">Profit of every product</a></p></section>@endif
@forelse($figures as $code => $of)
<section class="panel" aria-labelledby="books-{{ $code }}"><h2 id="books-{{ $code }}">{{ $M::WORLD[$code] ?? $code }}</h2>
    <div class="table-scroll"><table><caption>Money in, what it cost you, and what is left</caption><tbody>
    @foreach(\App\Http\Controllers\Admin\ShopBooksController::LINES as $key => [$name])
        @php($sum = in_array($key, ['net', 'gross', 'contribution', 'profit'], true))
        <tr><th scope="row">@if($sum)<strong>{{ $name }}</strong>@else{{ $name }}@endif</th>
        <td>@if(\App\Http\Controllers\Admin\ShopBooksController::sure($of, $key))@if($sum)<strong>{{ $M::signed($of[$key], $code) }}</strong>@else{{ in_array($key, ['revenue'], true) || $of[$key] === 0 ? '' : ($of[$key] > 0 ? '− ' : '+ ') }}{{ $M::label(abs($of[$key]), $code) }}@endif
            @else
            @php($why = \App\Http\Controllers\Admin\ShopBooksController::why($of, $key))
            <strong>{{ ['split' => 'In two currencies', 'later' => 'Not complete', 'missing' => 'Not known'][$why] }}</strong><br><span class="muted">{{ $M::signed($of[$key], $code) }} without what {{ $why === 'later' ? 'was booked later' : 'is missing' }}</span>@endif</td></tr>
    @endforeach
    </tbody></table></div>
    @if($of['mixed'] !== [])<p class="notice">Some of these sales cost you money in another currency ({{ implode(', ', $of['mixed']) }}). The site changes no money into another currency, so it cannot say what is left. Each amount is in the table of its own currency.</p>@endif
    @if($of['later'] !== [])<p class="notice">These days were closed, and more was booked later for them: {{ collect($of['later'])->map(fn (int $minor, string $key) => \App\Http\Controllers\Admin\ShopBooksController::LINES[$key][0].': '.$M::signed($minor, $code))->join('; ') }}. It is counted in the month it was booked in, so the numbers above are not complete.</p>@endif
    @php($gaps = $of['unknown'])
    @if(array_filter($gaps))<p class="notice">Not known: {{ collect([$gaps['pieces'] ? 'the cost of '.$gaps['pieces'].' '.($gaps['pieces'] === 1 ? 'piece' : 'pieces') : null, $gaps['fee'] ? 'the payment fee of '.$gaps['fee'].' '.($gaps['fee'] === 1 ? 'order' : 'orders') : null, $gaps['delivery'] ? 'what the carrier took for '.$gaps['delivery'].' '.($gaps['delivery'] === 1 ? 'order' : 'orders') : null,
        $gaps['purchase'] ? 'the delivery cost of '.$gaps['purchase'].' '.($gaps['purchase'] === 1 ? 'purchase' : 'purchases') : null, $gaps['lost'] ? 'the cost of '.$gaps['lost'].' lost, damaged or used '.($gaps['lost'] === 1 ? 'piece' : 'pieces') : null,
        $gaps['dispute'] ? 'how a bank’s question about '.($gaps['dispute'] === 1 ? 'a payment' : $gaps['dispute'].' payments').' ends' : null])->filter()->join(', ', ' and ') }}. <a class="plain-link" href="{{ route('admin.shop.books.missing') }}">Write it down</a></p>@endif
    <details><summary>Each kind of income and cost</summary><table><tbody>@foreach($of['accounts'] as $account => $minor)@if($minor !== 0 && in_array($account, [...\App\Services\Shop\Finance\Accounts::INCOME, ...\App\Services\Shop\Finance\Accounts::OFF, ...\App\Services\Shop\Finance\Accounts::GOODS, ...\App\Services\Shop\Finance\Accounts::SELLING, ...\App\Services\Shop\Finance\Accounts::RUNNING], true))<tr><th scope="row">{{ \App\Services\Shop\Finance\Accounts::NAMES[$account] }}</th><td>{{ $M::signed(in_array($account, \App\Services\Shop\Finance\Accounts::INCOME, true) ? -$minor : $minor, $code) }}</td></tr>@endif @endforeach</tbody></table></details>
</section>
@empty
<section class="panel"><h2>Nothing yet</h2><p>Nothing was sold on these days, and no cost was written down.</p></section>
@endforelse
@if($open !== [])
<section class="panel" aria-labelledby="books-open"><h2 id="books-open">Still to come and still to pay, on {{ $to->format('j F Y') }}</h2>
    <div class="table-scroll" tabindex="0" role="group" aria-label="Still to come and still to pay"><table><thead><tr><th scope="col">Currency</th><th scope="col">At the payment company</th><th scope="col">You owe suppliers</th><th scope="col">You owe partners</th><th scope="col">You owe buyers</th><th scope="col">Tax collected</th><th scope="col">Goods on the shelf</th></tr></thead><tbody>
    @foreach($open as $code => $of)<tr><th scope="row">{{ $M::WORLD[$code] ?? $code }}</th>@foreach($of as $minor)<td>{{ $M::signed($minor, $code) }}</td>@endforeach</tr>@endforeach
    </tbody></table></div>
    <p class="muted">This is right only when you <a class="plain-link" href="{{ route('admin.shop.books.costs') }}">write down</a> what the payment company paid to your bank and what you paid for purchases. The goods are counted at what you paid for them. Tax collected is the tax inside your sales, by the rates you entered. Your adviser says what you owe the tax office.</p>
</section>
@endif
@if($cash !== [])
<section class="panel" aria-labelledby="books-cash"><h2 id="books-cash">Money that moved</h2>
    <div class="table-scroll"><table><thead><tr><th scope="col">Where</th><th scope="col">Came in</th><th scope="col">Went out</th></tr></thead><tbody>
    @foreach($cash as $code => $places)@foreach($places as $place => $of)<tr><th scope="row">{{ \App\Services\Shop\Finance\Accounts::NAMES[$place] }}, {{ $code }}</th><td>{{ $M::signed($of['in'], $code) }}</td><td>{{ $M::signed($of['out'], $code) }}</td></tr>@endforeach @endforeach
    </tbody></table></div></section>
@endif
@include('admin.shop.books-days', ['at' => 'admin.shop.books'])
<section class="panel no-print" aria-labelledby="books-keep"><h2 id="books-keep">Keep it</h2>
    <p><a class="plain-link" href="{{ route('admin.shop.books.csv', ['from' => $from->toDateString(), 'to' => $to->toDateString()]) }}">Download this page for Excel (CSV)</a></p>
    <p><button type="button" data-print hidden>Print, or save as PDF</button></p>
    @can('shop.books-write')@if(\App\Services\Shop\Finance\Books::isOn())<form method="post" action="{{ route('admin.shop.books.run') }}" data-once>@csrf<p>The site writes everything down every hour, and looks through all older orders once a day. You can do it now. Nothing is written twice.</p><button>Bring the books up to date</button></form>@endif @endcan
</section>
</div>
@endsection
