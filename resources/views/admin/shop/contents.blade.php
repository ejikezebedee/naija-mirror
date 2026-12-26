@extends('layouts.admin')
@section('title', 'Texts and pages of the shop')
@section('content')
<div class="admin-heading"><div><div class="kicker">@can('shop.manage')<a href="{{ route('admin.shop') }}">Shop</a>@else Shop @endcan</div><h1>Texts and pages</h1><p>Write, look at it, then publish. You can always go back to an earlier version.</p></div></div>
<div class="panel table-scroll">
    <table>
        <thead><tr><th scope="col">Where</th><th scope="col">Buyers see</th><th scope="col">Draft</th></tr></thead>
        <tbody>@foreach($spots as $row)<tr><td><a href="{{ route('admin.shop.content.edit', $row['spot']) }}">{{ $row['name'] }}</a></td>
            <td>{{ $row['live'] ? 'Your version of '.$row['live']->published_at->format('j M Y, H:i').' UTC' : 'Nothing' }}</td><td>{{ $row['draft'] ? 'Changed '.$row['draft']->updated_at->format('j M Y, H:i').' UTC, not published' : 'None' }}</td></tr>@endforeach</tbody>
    </table>
</div>
<form class="panel" method="post" action="{{ route('admin.shop.content.pages') }}" data-once>@csrf
    <h2>A new page</h2>
    <p class="muted">For a guide, a lookbook or an offer. It gets its own address in the shop, made from the title, and keeps it.</p>
    <label>Title<input name="title" required maxlength="120" value="{{ old('title') }}"></label>
    <label>Start with the same blocks as<select name="like"><option value="">Nothing, an empty page</option>@foreach($spots->where('spot', '!=', 'bar') as $row)@if($row['live'] || $row['draft'])<option value="{{ $row['spot'] }}">{{ $row['name'] }}</option>@endif @endforeach</select></label>
    <button class="primary">Start the page</button>
</form>
@endsection
