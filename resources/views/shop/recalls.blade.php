@extends('layouts.public')
@section('title', 'Product recalls and safety warnings | '.config('app.name'))
@section('description', 'Products from our shop that are not safe, and what to do if you have one.')
@section('canonical', route('shop.recalls'))
@section('content')
<article class="article-page shop-recalls">
    <h1>Product recalls and safety warnings</h1>
    @forelse($recalls as $recall)
    <section class="recall" id="recall-{{ $recall->id }}" aria-labelledby="recall-{{ $recall->id }}-title">
        <h2 id="recall-{{ $recall->id }}-title">{{ \App\Models\ProductRecall::KINDS[$recall->kind] }}</h2>
        <h3>{{ $recall->product_name }}</h3>
        @if($recall->product?->media?->isPublic())<img src="{{ $recall->product->media->url(480) }}" width="240" height="240" alt="Picture of the product">@endif
        <dl class="product-specs">
            @if($recall->sizes)<div><dt>Size</dt><dd>{{ implode(', ', $recall->sizes) }}</dd></div>@endif
            <div><dt>How to recognise it</dt><dd>{{ $recall->identifier }}</dd></div>
            <div><dt>Where it was sold</dt><dd>In our shop on this website</dd></div>
            @if($recall->sold_from)<div><dt>Sold from</dt><dd>{{ $recall->sold_from->format('j F Y') }}</dd></div>@endif
            @if($recall->sold_until)<div><dt>Sold until</dt><dd>{{ $recall->sold_until->format('j F Y') }}</dd></div>@endif
            <div><dt>Published on</dt><dd>{{ $recall->published_at?->format('j F Y') }}</dd></div>
        </dl>
        @if($recall->kind === 'recall')<p><strong>Stop using it immediately.</strong></p>@endif
        <h3>The danger</h3><p>{!! nl2br(e($recall->hazard)) !!}</p>@if($recall->hazard_de)<p lang="de" translate="no">{!! nl2br(e($recall->hazard_de)) !!}</p>@endif
        <h3>What to do now</h3><p>{!! nl2br(e($recall->todo)) !!}</p>@if($recall->todo_de)<p lang="de" translate="no">{!! nl2br(e($recall->todo_de)) !!}</p>@endif
        @if($recall->remedies)<h3>{{ count($recall->remedies) > 1 ? 'You can choose' : 'What you get' }}</h3><ul>@foreach($recall->remedies as $remedy)<li>{{ \App\Models\ProductRecall::REMEDIES[$remedy] }}</li>@endforeach</ul><p>This costs you nothing.</p>@endif
        <p>@if($recall->phone)<span>Call us free of charge:</span> <a href="tel:{{ preg_replace('/[^0-9+]/', '', $recall->phone) }}">{{ $recall->phone }}</a>. @endif<a href="{{ \App\Services\Shop\Care\Tickets::isOpen() ? route('contact', ['category' => 'order']) : route('contact') }}">Write to us</a></p>
        <p>If you gave it to somebody else, please tell them.</p>
    </section>
    @empty<p>There are no recalls or safety warnings for our products now.</p>
    @endforelse
</article>
@endsection
