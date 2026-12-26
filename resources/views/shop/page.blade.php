@extends('layouts.public')
@php($about = $summary ?? $title.' from The Naija Mirror shop.')
@section('title', $title.' | Shop | '.config('app.name'))
@section('description', $about)
@section('canonical', $url)
@section('robots', \App\Support\Robots::for(true))
@section('schema')@include('partials.json-ld', ['data' => app(\App\Services\Seo\SchemaBuilder::class)->webPage('WebPage', $url, $title, $about, [['name' => 'Home', 'item' => route('home')], ['name' => 'Shop', 'item' => route('shop')], ['name' => $title, 'item' => $url]])])@endsection
@section('content')
<nav class="crumb" aria-label="Breadcrumb"><a href="{{ route('shop') }}">Shop</a> / {{ $title }}</nav>
<header class="room-title"><h1>{{ $title }}</h1>@if($summary)<p>{{ $summary }}</p>@endif</header>
<p class="shop-cart-link"><a href="{{ route('shop.cart') }}">Your cart<span data-cart-shown></span></a></p>
@include('partials.shop-blocks', ['choose' => true])
@endsection
