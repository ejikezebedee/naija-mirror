@extends('layouts.minimal')
@section('title', $title)
@section('content')
<h1>{{ $title }}</h1>
<p>{{ $message }}</p>
<p><a class="plain-link" href="{{ route('home') }}">Return to the front page</a></p>
@endsection
