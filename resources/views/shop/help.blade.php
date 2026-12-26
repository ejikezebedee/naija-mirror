@extends('layouts.public')
@section('title', 'Help with our shop | '.config('app.name'))
@section('description', 'Answers about orders, delivery and returns in our shop, and how to reach us.')
@section('canonical', route('shop.help'))
@if($q !== '')@section('robots', 'noindex,follow')@endif
@section('content')
<article class="article-page shop-help">
    <h1>Help with our shop</h1>
    @if($all > 0)
    <form method="get" action="{{ route('shop.help') }}" role="search" class="help-search"><label for="help-q">Search the answers</label><span><input id="help-q" name="q" type="search" maxlength="100" value="{{ $q }}"><button>Search</button></span></form>
    @endif
    @if($q !== '' && $questions->isEmpty())<p role="status">Nothing found for “{{ $q }}”. <a href="{{ route('shop.help') }}">Show all answers</a></p>@endif
    @foreach($questions as $about => $some)
    <section class="shop-questions"><h2>{{ $about === '' ? 'Questions and answers' : $about }}</h2>
        @foreach($some as $one)<details @if($q !== '') open @endif><summary>{{ $one->question }}</summary><p>{!! nl2br(e($one->answer)) !!}</p></details>@endforeach
    </section>
    @endforeach
    @if(\App\Services\Shop\Returns\Returns::isOpen() || \App\Services\Shop\Returns\Returns::canWithdraw())
    <section class="shop-text"><h2>Give something back</h2>
        @if(\App\Services\Shop\Returns\Returns::isOpen())<p>Open the link in your receipt and choose “Send something back”. You do not need an account.</p>
        @include('shop.return-rules')@endif
        @if(\App\Services\Shop\Returns\Returns::canWithdraw())<p><a href="{{ route('shop.withdraw') }}">Withdraw from an order</a></p>@endif
    </section>
    @endif
    <section class="shop-text"><h2>Write to us</h2>
        <p><a href="{{ \App\Services\Shop\Care\Tickets::isOpen() ? route('contact', ['category' => 'order']) : route('contact') }}">Send us a message</a>. If you have an order, write its number: it is on your receipt.</p>
    </section>
</article>
@endsection
