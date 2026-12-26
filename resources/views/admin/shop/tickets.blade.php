@extends('layouts.admin')
@section('title', 'Messages of buyers')
@section('content')
<div class="admin-heading"><div><div class="kicker">Shop</div><h1>Messages of buyers</h1><p>{{ $figures['open'] === 0 ? 'Nobody waits for an answer.' : ($figures['open'] === 1 ? 'One buyer waits for you.' : $figures['open'].' buyers wait for you.') }}{{ $figures['late'] ? ' Waited too long: '.$figures['late'].'.' : '' }}</p></div></div>
@include('admin.shop.care-links')
@unless(\App\Support\ShopSwitch::Tickets->isOn())<div class="notice">New messages are switched off on the page “Switches”. You can finish those you have.</div>@endunless
<nav class="filter" aria-label="Which messages">@foreach(['open' => 'Wait for us', 'mine' => 'Mine', 'waiting' => 'Wait for the buyer', 'solved' => 'Solved', 'all' => 'All'] as $key => $name)<a href="{{ route('admin.shop.tickets', $key === 'open' ? [] : ['show' => $key]) }}" @if($show === $key) aria-current="true" class="pill" @endif>{{ $name }}</a> @endforeach</nav>
<div class="panel table-scroll">
    <table>
        <thead><tr><th scope="col">Message</th><th scope="col">About</th><th scope="col">Order</th><th scope="col">Last written</th><th scope="col">Priority</th><th scope="col">Who</th><th scope="col">How it stands</th></tr></thead>
        <tbody>
        @forelse($tickets as $t)
            <tr><td><a href="{{ route('admin.shop.tickets.show', $t) }}">{{ $t->number }}</a></td><td>{{ $t->subject }}</td><td>@if($t->order)<a href="{{ route('admin.shop.order', $t->order) }}">{{ $t->order->number() }}</a>@endif</td><td>{{ $t->last_message_at->format('j M Y, H:i') }}</td>
                <td>{{ \App\Models\ShopTicket::PRIORITIES[$t->priority] ?? $t->priority }}</td><td>{{ $t->user->name ?? 'Nobody yet' }}</td><td>{{ \App\Models\ShopTicket::STATUSES[$t->status] ?? $t->status }}@if($t->escalated_at && in_array($t->status, ['new', 'open'], true)) · <strong>Waited too long</strong>@endif{{ $t->was_solved === false ? ' · The buyer said it was not solved' : '' }}</td></tr>
        @empty<tr><td colspan="7">No messages here.</td></tr>
        @endforelse
        </tbody>
    </table>
    {{ $tickets->links() }}
</div>
<div class="panel"><h2>The last 90 days</h2>
    <p>{{ $figures['count'] }} {{ $figures['count'] === 1 ? 'message' : 'messages' }} of buyers. @if($figures['first'] !== null) The first answer came after {{ $figures['first'] }} hours on average.@endif @if($figures['solve'] !== null) Solved after {{ $figures['solve'] }} hours on average.@endif @if($figures['yes'] + $figures['no'] > 0) Buyers said “solved” {{ $figures['yes'] }} times and “not solved” {{ $figures['no'] }} times.@endif</p>
</div>
@endsection
