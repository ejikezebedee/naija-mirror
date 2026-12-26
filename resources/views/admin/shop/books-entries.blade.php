@extends('layouts.admin')
@section('title', 'All entries')
@section('content')
@php($M = \App\Support\Money::class)
@php($names = \App\Services\Shop\Finance\Accounts::NAMES)
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop.books') }}">Books</a></div><h1>All entries</h1><p>Every entry has two equal sides: where money came from, and where it went. Accountants call them credit and debit. Entries are never changed or deleted. A mistake is taken back by the opposite entry.</p></div></div>
@include('admin.shop.books-links')
@if($closed)<div class="notice">Closed until the end of {{ \Illuminate\Support\Carbon::parse($closed.'-01')->format('F Y') }}.</div>@endif
@if($problems !== null)<div class="notice" role="status">{{ $problems === [] ? 'Checked. Every entry has two equal sides, and none was changed.' : 'Something is wrong with '.count($problems).' of the entries: number '.implode(', ', array_slice($problems, 0, 20)).'. Somebody changed the database itself. Do not close a month. Tell the person who looks after the site.' }}</div>@endif
<div class="panel table-scroll" tabindex="0" role="group" aria-label="Entries"><table><thead><tr><th scope="col">Number</th><th scope="col">Day</th><th scope="col">What</th><th scope="col">Went to (debit)</th><th scope="col">Came from (credit)</th></tr></thead><tbody>
@forelse($bookings as $b)<tr><td>{{ $b->id }}</td><td>{{ $b->booked_on->format('j M Y') }}@unless($b->booked_on->equalTo($b->happened_on))<br><span class="muted">happened {{ $b->happened_on->format('j M Y') }}</span>@endunless</td>
    <td>{{ $b->label() }}@if($b->order)<br>@can('shop.orders')<a class="plain-link" href="{{ route('admin.shop.order', $b->order_id) }}">Order {{ $b->order->number() }}</a>@else Order {{ $b->order->number() }}@endcan @endif @if($b->reverses_id)<br><span class="muted">takes back number {{ $b->reverses_id }}</span>@endif</td>
    <td>@foreach($b->lines->where('debit_minor', '>', 0) as $l){{ $names[$l->account] }}: {{ $M::label($l->debit_minor, $b->currency) }}<br>@endforeach</td>
    <td>@foreach($b->lines->where('credit_minor', '>', 0) as $l){{ $names[$l->account] }}: {{ $M::label($l->credit_minor, $b->currency) }}<br>@endforeach</td></tr>
@empty<tr><td colspan="5">Nothing on these days.</td></tr>@endforelse
</tbody></table></div>
{{ $bookings->links() }}
@include('admin.shop.books-days', ['at' => 'admin.shop.books.entries'])
<section class="panel" aria-labelledby="entries-keep"><h2 id="entries-keep">For your adviser</h2>
    <p><a class="plain-link" href="{{ route('admin.shop.books.entries.csv', ['from' => $from->toDateString(), 'to' => $to->toDateString()]) }}">Download these entries for Excel (CSV)</a></p>
    <p><a class="plain-link" href="{{ route('admin.shop.books.entries', ['check' => 1]) }}">Check that no entry was changed</a></p>
</section>
@can('shop.books-write')
<form class="panel" method="post" action="{{ route('admin.shop.books.close') }}">@csrf<h2>Close a month</h2>
    <p>Do this when your adviser has the numbers. After that nothing is written into that month or any before it. What comes later goes into the next month. It cannot be opened again.</p>
    <label>Month<select name="month">@for($i = 1, $m = now('UTC')->startOfMonth()->subMonth(); $i <= 24; $i++, $m = $m->copy()->subMonth())@if($m->format('Y-m') > (string) $closed)<option value="{{ $m->format('Y-m') }}" @selected(old('month') === $m->format('Y-m'))>{{ $m->format('F Y') }}</option>@endif @endfor</select></label>
    <label class="check"><input type="checkbox" name="sure" value="1" required> Yes, close this month and every month before it, for good</label>
    <button>Close the month</button></form>
@endcan
@endsection
