@extends('layouts.public')
@section('title', $title.' | Shop | '.config('app.name'))
@section('canonical', route('shop'))
@section('robots', 'noindex,nofollow')
@section('content')
<section class="member-form member-single" aria-labelledby="back-title">
    <h1 id="back-title">{{ $title }}</h1>
    <p role="status">{{ $text }}</p>
    @isset($what)<p translate="no"><strong>{{ $what }}</strong></p>@endisset
    @isset($action)<form method="post" action="{{ $action }}">@csrf<button>{{ $button }}</button></form>
    @else<p><a href="{{ route('shop') }}">To the shop</a></p>@endisset
</section>
@endsection
