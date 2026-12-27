@extends('layouts.public')
@section('title-keep', '1')
@section('title', 'Design your own '.$product->name.' | '.config('app.name'))
@section('description', 'Put your own text and pictures on '.$product->name.'.')
@section('robots', 'noindex,nofollow')
@push('head')
<link rel="stylesheet" href="{{ asset('assets/studio.css') }}?v={{ $assetVersion }}">
<script src="{{ asset('assets/studio.js') }}?v={{ $assetVersion }}" defer></script>
@endpush
@section('content')
<nav class="crumb" aria-label="Breadcrumb"><a href="{{ route('shop') }}">Shop</a> / <a href="{{ $product->url() }}" translate="no">{{ $product->name }}</a></nav>
<h1 class="studio-title">Design your own <span translate="no">{{ $product->name }}</span></h1>
<noscript><p class="notice">The studio needs JavaScript. Turn it on in your browser and load this page again.</p></noscript>
@if($errors->any())<div role="alert" class="notice"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
<div class="studio" data-phrases-live="studio" data-studio="{{ json_encode($config) }}" hidden>
    <div class="studio-bar">
        <div class="studio-sides" role="group" aria-label="Side of the T-shirt" data-sides></div>
        <div class="studio-tools" role="group" aria-label="Steps and view">
            <button type="button" data-do="undo">Undo</button><button type="button" data-do="redo">Redo</button>
            <button type="button" data-do="out" aria-label="Smaller view">−</button><button type="button" data-do="in" aria-label="Larger view">+</button>
            <button type="button" data-do="grid" aria-pressed="false">Grid</button><button type="button" data-do="full" aria-pressed="false">Full screen</button>
        </div>
    </div>
    <div class="studio-add" role="group" aria-label="Add to the design">
        <button type="button" data-add="text">Add text</button>
        <button type="button" data-add="image">Add picture</button>
        <button type="button" data-add="rect">Box</button><button type="button" data-add="ellipse">Circle</button><button type="button" data-add="line">Line</button>
    </div>
    <div class="studio-stage" data-stage tabindex="0" role="application" aria-label="Your design. Arrow keys move what you chose, Delete removes it."></div>
    <div class="studio-side">
        <p class="studio-status" role="status" data-status>Nothing to save yet.</p>
        <p class="sr-only" role="status" data-say></p>
        <ul class="studio-problems" data-problems aria-label="What to look at"></ul>
        <form class="studio-props" data-props hidden></form>
        <fieldset class="studio-layers"><legend>In this design, top first</legend><ul data-layers></ul></fieldset>
        <div class="studio-done">
            <p class="studio-price" data-price></p>
            <button type="button" class="buy-button" data-do="check">See what we print</button>
        </div>
        <details><summary>My designs</summary>
            <label>Name<input maxlength="80" data-name value="My design"></label>
            <ul data-designs></ul>
            <button type="button" data-do="new">Start a new one</button>
            @if(! session()->has('reader_hash'))<p class="muted">Kept for {{ \App\Services\Studio\Studio::KEPT }} days on this device. <a href="{{ route('reader') }}">Sign in</a> to keep them in your account.</p>@endif
        </details>
        <details><summary>Earlier versions</summary><ul data-versions></ul></details>
    </div>
    <dialog class="studio-dialog" data-upload aria-labelledby="studio-upload-title">
        <form method="dialog"><h2 id="studio-upload-title">Add a picture</h2>
            <label>JPEG, PNG or WebP<input type="file" accept="image/jpeg,image/png,image/webp" data-file></label>
            <label class="check"><input type="checkbox" data-rights> I made this picture, or I have permission to print it</label>
            <p role="alert" data-upload-error></p>
            <div class="studio-buttons"><button type="button" class="buy-button" data-do="upload">Add picture</button><button value="cancel">Cancel</button></div>
        </form>
    </dialog>
    <dialog class="studio-dialog" data-approve aria-labelledby="studio-approve-title">
        <form method="post" action="{{ route('shop.cart.add') }}" data-cart>
            @csrf <input type="hidden" name="product" value="{{ $product->id }}"><input type="hidden" name="artwork">
            <h2 id="studio-approve-title">This is what we print</h2>
            <div class="studio-pictures" data-pictures></div>
            <ul class="studio-problems" data-approve-problems></ul>
            <p class="studio-price" data-approve-price></p>
            @if($buyable)
            @if($product->options)
            <fieldset class="size-choice"><legend>Size</legend>@foreach(array_keys($product->options) as $size)
            @php($soon = $product->comesLater((string) $size))
            @php($gone = ! $soon && $product->leftOf((string) $size) === 0)
            <label><input type="radio" name="option" value="{{ $size }}" required @disabled($gone)> <span>{{ $size }}{{ $soon ? ' ('.mb_strtolower(\App\Models\Product::LATER[$product->later()['kind']]).')' : ($gone ? ' (sold out)' : '') }}</span></label>
            @endforeach</fieldset>
            @endif
            @if($product->hasLater())<p class="notice product-later"><strong>{{ $product->laterLabel() }}.</strong> {{ $product->later()['note'] }} You pay now.</p>@endif
            <label>How many<input type="number" name="quantity" value="1" min="1" max="{{ \App\Support\Cart::MAX_QUANTITY }}" inputmode="numeric" required></label>
            <label class="check"><input type="checkbox" data-approve-rights> The text is spelled right, and I may use everything in this design</label>
            @else<p>You cannot order this T-shirt yet. Your design is saved.</p>@endif
            <p role="alert" data-approve-error></p>
            <div class="studio-buttons">@if($buyable)<button type="button" class="buy-button" data-do="approve">Approve and add to cart</button>@endif<button type="button" data-do="share">Share or save the picture</button><button type="button" data-do="close">Go back</button></div>
        </form>
    </dialog>
</div>
@endsection
