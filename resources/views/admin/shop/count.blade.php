@extends('layouts.admin')
@section('title', 'Count '.$count->id)
@section('content')
@php($open = $count->closed_at === null)
<div class="admin-heading"><div><div class="kicker">@can('shop.manage')<a href="{{ route('admin.shop') }}">Shop</a>@else Shop @endcan / <a href="{{ route('admin.shop.counts') }}">Count</a></div><h1>{{ $count->place_name }}, {{ $count->created_at->format('j F Y') }}</h1>
    <p>{{ $open ? 'Write what you find. Leave a box empty if you did not count it. Save as often as you like.' : 'Finished '.$count->closed_at->format('j F Y, H:i').'.' }}</p></div></div>
@include('admin.shop.stock-links')
@php($said = fn ($line) => $line->difference() === 0 ? 'Right' : abs($line->difference()).($line->difference() < 0 ? ' missing' : ' more'))
@if($open)<p>{{ $count->place_id === null ? 'Count everything that lies there, also what is sold but not sent yet. The site knows about those.' : 'If pieces that are sold and not sent yet lie at this place, leave them out.' }}</p>@endif
<form class="panel table-scroll" method="post" action="{{ route('admin.shop.counts.save', [$count, 'page' => $rows->currentPage()]) }}">@csrf @method('PUT')
    <table><thead><tr><th scope="col">Size</th><th scope="col">Code</th><th scope="col">Shelf</th><th scope="col">You counted</th><th scope="col">Compared</th></tr></thead><tbody>
    @forelse($rows as $r)
        @php($key = $r['variant']->id)
        @php($line = $lines->get($r['product']->id.'|'.$r['option']))
        @php($label = $r['product']->name.($r['option'] === '' ? '' : ', '.$r['option']))
        @if($open || $line)<tr><td>{{ $label }}@if($open && $r['waiting'])<br><span class="muted">{{ $r['waiting'] }} sold, still to be sent</span>@endif</td><td>{{ $r['variant']->sku }}</td><td>{{ $count->place_id ? ($r['places'][$count->place_id] ?? null)?->shelf : $r['variant']->shelf }}</td>
            <td>@if($open)<input type="number" min="0" max="1000000" inputmode="numeric" name="counted[{{ $key }}]" value="{{ old('counted.'.$key, $line?->counted) }}" aria-label="{{ $label }}">@else{{ $line->counted }}@endif</td>
            <td>@if($line)<span @class(['trend-down' => $line->difference() < 0])>{{ $said($line) }}</span>@endif</td></tr>@endif
    @empty<tr><td colspan="5">No sizes with a number yet.</td></tr>@endforelse
    </tbody></table>
    @if($open && $rows->isNotEmpty())<button class="primary">Save</button>@if($rows->hasPages())<p class="muted">Save before you open the next page.</p>@endif @endif
</form>
{{ $rows->links() }}
@if($open)
<div class="panel"><p>When you finish, the differences go into your stock. What was sold after you counted a size stays sold.</p>
    <form method="post" action="{{ route('admin.shop.counts.close', $count) }}" data-once>@csrf<button @disabled($lines->isEmpty())>Finish the count</button></form>
    <form method="post" action="{{ route('admin.shop.counts.destroy', $count) }}">@csrf @method('DELETE')<button>Drop it, change nothing</button></form></div>
@endif
@endsection
