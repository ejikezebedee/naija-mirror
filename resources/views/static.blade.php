@extends('layouts.public')
@section('title',$title.' | '.config('app.name'))
@section('content')<article class="article-page"><h1>{{ $title }}</h1><div class="article-body"><p>{{ $copy }}</p></div></article>@endsection
