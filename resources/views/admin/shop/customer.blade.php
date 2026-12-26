@extends('layouts.admin')
@section('title', 'Buyer')
@section('content')
@php($date = fn ($on) => $on ? \Illuminate\Support\Carbon::parse($on)->format('j F Y') : '')
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop.customers') }}">Buyers</a></div><h1>{{ $name ?: 'Buyer' }}</h1><p>{{ $email }}. {{ $account ? 'Has an account since '.$date($account).'.' : 'No account.' }}</p>
    <p>{{ collect($groups)->map(fn ($g) => \App\Services\Shop\Care\CustomerFile::GROUPS[$g])->join(', ') }}</p></div></div>
@can('shop.money')<div class="panel"><h2>What they spent</h2>
    <p>{{ $spent === [] ? 'Nothing yet.' : collect($spent)->map(fn ($sum, $currency) => \App\Support\Money::label($sum, $currency))->join(', ', ' and ').', after refunds. Different currencies are never added up.' }}</p>
</div>@endcan
<div class="panel table-scroll"><h2>Orders</h2>
    <table><thead><tr><th scope="col">Order</th><th scope="col">Paid</th><th scope="col">What</th>@can('shop.money')<th scope="col">Amount</th><th scope="col">Given back</th>@endcan<th scope="col">How it stands</th></tr></thead><tbody>
    @forelse($orders as $o)<tr><td><a href="{{ route('admin.shop.order', $o) }}">{{ $o->number() }}</a></td><td>{{ $o->paid_at?->format('j M Y') }}</td><td>{{ $o->items->map->label()->join('; ') }}</td>
        @can('shop.money')<td>{{ $o->total() }}{{ $o->provider === 'practice' ? ' (practice, no money)' : '' }}</td><td>{{ $o->relationLoaded('refunds') ? $o->refunds->where('state', \App\Models\ShopRefund::DONE)->map(fn ($r) => $r->amount().' on '.$r->done_at?->format('j M Y'))->join('; ') : '' }}</td>@endcan<td>{{ $o->statusLabel() }}</td></tr>
    @empty<tr><td colspan="6">No orders.</td></tr>@endforelse
    </tbody></table>
</div>
@if($returns->isNotEmpty())<div class="panel table-scroll"><h2>Returns</h2><table><tbody>@foreach($returns as $r)<tr><td><a href="{{ route('admin.shop.returns.show', $r) }}">{{ $r->number }}</a></td><td>{{ $r->created_at->format('j M Y') }}</td><td>{{ $r->items->map->label()->join('; ') }}</td><td>{{ $r->reasonLabel() }}</td><td>{{ \App\Models\ShopReturn::STATUSES[$r->status] ?? $r->status }}</td></tr>@endforeach</tbody></table></div>@endif
@if($tickets->isNotEmpty())<div class="panel table-scroll"><h2>Messages</h2><table><tbody>@foreach($tickets as $t)<tr><td><a href="{{ route('admin.shop.tickets.show', $t) }}">{{ $t->number }}</a></td><td>{{ $t->created_at->format('j M Y') }}</td><td>{{ $t->subject }}</td><td>{{ $t->messages->whereIn('kind', ['customer', 'staff'])->count() }} written</td><td>{{ \App\Models\ShopTicket::STATUSES[$t->status] ?? $t->status }}{{ $t->was_solved === false ? ' · The buyer said it was not solved' : '' }}</td></tr>@endforeach</tbody></table></div>@endif
@if($reviews->isNotEmpty())<div class="panel table-scroll"><h2>Reviews</h2><table><tbody>@foreach($reviews as $r)<tr><td>{{ $r->product?->name }}</td><td>{{ $r->stars }} of 5 stars</td><td>{{ $r->text }}</td><td>{{ ['approved' => 'Shown', 'refused' => 'Not shown', 'waiting' => 'Waits for you'][$r->status] ?? $r->status }}</td></tr>@endforeach</tbody></table></div>@endif
@if($points || $book->isNotEmpty())<div class="panel table-scroll"><h2>Points: {{ $points }}</h2><table><tbody>@foreach($book as $e)<tr><td>{{ $date($e->created_at) }}</td><td>{{ $e->points > 0 ? '+' : '' }}{{ $e->points }}</td><td>{{ \App\Services\Shop\Loyalty::KINDS[$e->kind] ?? $e->kind }}</td></tr>@endforeach</tbody></table></div>@endif
@if($bill)<div class="panel"><h2>Last details for a bill</h2><p class="preserve">{{ $bill->billTo() }}</p></div>@endif
<div class="panel table-scroll"><h2>What they agreed to</h2>
    @if($consents === [])<p>Nothing. Do not send them advertising.</p>@else<table><thead><tr><th scope="col">What</th><th scope="col">Now</th><th scope="col">Since</th><th scope="col">The words</th></tr></thead><tbody>@foreach($consents as $c)<tr><td>{{ $c['what'] }}</td><td>{{ $c['now'] }}</td><td>{{ $date($c['on']) }}</td><td>{{ $c['words'] }}</td></tr>@endforeach</tbody></table>@endif
</div>
<div class="panel"><h2>Tags</h2>
    @foreach($tags as $tag)<form class="inline-form" method="post" action="{{ route('admin.shop.customers.untag', $hash) }}">@csrf @method('DELETE')<input type="hidden" name="tag" value="{{ $tag }}"><span class="pill">{{ $tag }}</span> <button>Remove<span class="sr"> {{ $tag }}</span></button></form>@endforeach
    <form class="inline-form" method="post" action="{{ route('admin.shop.customers.tag', $hash) }}">@csrf<label>New tag<input name="tag" required maxlength="40"></label><button>Add</button></form>
</div>
<div class="panel"><h2>Notes</h2>
    <p class="muted">Only colleagues see them. Write what helps you to help this person, nothing about health, religion or politics. The person has the right to ask for them. Notes and tags are deleted after 13 months.</p>
    @foreach($notes as $note)<p class="preserve"><strong>{{ $note->created_at->format('j F Y') }}{{ $note->user ? ', '.$note->user->name : '' }}</strong>
{{ $note->body }}</p><form method="post" action="{{ route('admin.shop.customers.note.destroy', [$hash, $note->id]) }}">@csrf @method('DELETE')<button>Delete<span class="sr"> the note of {{ $note->created_at->format('j F Y') }}</span></button></form>@endforeach
    <form method="post" action="{{ route('admin.shop.customers.note', $hash) }}" data-once>@csrf<label>New note<textarea name="note" rows="3" required maxlength="2000"></textarea></label><button>Save the note</button></form>
</div>
@endsection
