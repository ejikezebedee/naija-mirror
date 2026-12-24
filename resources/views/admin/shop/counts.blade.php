@extends('layouts.admin')
@section('title', 'Count the stock')
@section('content')
<div class="admin-heading"><div><div class="kicker">@can('shop.manage')<a href="{{ route('admin.shop') }}">Shop</a>@else Shop @endcan</div><h1>Count</h1><p>Count what is really there. The shop can stay open while you count.</p></div></div>
@include('admin.shop.stock-links')
<form class="panel" method="post" action="{{ route('admin.shop.counts.store') }}">@csrf
    @if($places->isNotEmpty())<label>Where do you count?<select name="place"><option value="">Main place</option>@foreach($places as $p)<option value="{{ $p->id }}" @selected((string) old('place') === (string) $p->id)>{{ $p->name }}</option>@endforeach</select></label>@endif
    <button class="primary">Start counting</button></form>
<div class="panel table-scroll"><table><thead><tr><th scope="col">Started</th><th scope="col">Where</th><th scope="col">Sizes counted</th><th scope="col">Finished</th></tr></thead><tbody>
    @forelse($counts as $c)<tr><td><a href="{{ route('admin.shop.counts.show', $c) }}">{{ $c->created_at->format('j M Y, H:i') }}</a></td><td>{{ $c->place_name }}</td><td>{{ $c->lines_count }}</td><td>{{ $c->closed_at?->format('j M Y, H:i') ?? 'Not yet' }}</td></tr>@empty<tr><td colspan="4">No counts yet.</td></tr>@endforelse
</tbody></table>{{ $counts->links() }}</div>
@endsection
