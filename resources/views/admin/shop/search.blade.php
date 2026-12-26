@extends('layouts.admin')
@section('title', 'Search in the shop')
@section('content')
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop') }}">Shop</a></div><h1>Search in the shop</h1><p>What people typed in the last 30 days. The site counts the words, never who typed them.</p></div></div>
@include('admin.shop.marketing-links')
@unless(\App\Support\ShopSwitch::Suggest->isOn())<div class="notice">Suggestions are switched off on the Shop page, so nothing new is counted.</div>@endunless
@foreach(['Found nothing' => $nothing, 'Found something' => $often] as $title => $rows)
<section class="panel"><h2>{{ $title }}</h2>
@if($rows->isEmpty())<p>Nothing yet.</p>@else<div class="table-scroll"><table><thead><tr><th scope="col">Words</th><th scope="col">Times</th>@if($loop->last)<th scope="col">Products found</th>@endif</tr></thead><tbody>
@foreach($rows as $row)<tr><td>{{ $row->words }}</td><td>{{ $row->times }}</td>@if($loop->parent->last)<td>{{ $row->found }}{{ $row->exact ? '' : ' (similar words)' }}</td>@endif</tr>@endforeach
</tbody></table></div>@endif</section>
@endforeach
<form class="panel" method="post" action="{{ route('admin.shop.search.first') }}">@csrf @method('PUT')<h2>Words shown first</h2>
<p>Buyers see these when they open the search, before they type. You choose them; what visitors typed is never shown to anybody else. One search for each line, at most {{ \App\Services\Shop\SearchWords::MOST_FIRST }}. A line that finds nothing in the shop is left out.</p>
<label for="search-first">Searches</label><textarea id="search-first" name="first" rows="6" maxlength="2000">{{ old('first', implode("\n", $first)) }}</textarea>
@error('first')<p class="error" role="alert">{{ $message }}</p>@enderror
<button class="primary">Save</button></form>
<form class="panel" method="post" action="{{ route('admin.shop.search.update') }}">@csrf @method('PUT')<h2>Other words for the same thing</h2>
<p>If people look for a word that your products do not use, say here what they mean. One line for each word, for example: <code>hoodie = shirt</code>. The site already knows the usual words for shirts, songs, downloads and colours in English, German, French, Spanish and Portuguese.</p>
<label for="search-words">Your words</label><textarea id="search-words" name="words" rows="8" maxlength="20000">{{ old('words', collect($words)->map(fn ($w) => $w['word'].' = '.$w['means'])->join("\n")) }}</textarea>
@error('words')<p class="error" role="alert">{{ $message }}</p>@enderror
<button class="primary">Save</button></form>
@endsection
