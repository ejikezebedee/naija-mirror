@extends('layouts.minimal')
@section('content')
<p class="kicker">Error {{ $code }}</p>
<h1>@yield('heading')</h1>
<p>@yield('message')</p>
<p><a class="plain-link" href="{{ url('/') }}">Go to the front page</a> · <a class="plain-link" href="{{ url('/search') }}">Search the Mirror</a></p>
@endsection
