@extends('layouts.public')
@section('title', 'Data | '.config('app.name'))
@section('description', 'The datasets behind our reporting, with their sources and methods, free to download.')
@section('canonical', route('data'))
@section('robots', \App\Support\Robots::for($datasets->isNotEmpty()))
@section('content')
<article class="article-page data-page">
    <header class="section-hero">
        <p class="kicker">Data journalism</p>
        <h1>The data behind our stories</h1>
        <p class="standfirst">Every chart we publish comes from one of these datasets. Each one says where the numbers come from and how we put them together, and you can download it.</p>
    </header>
    @forelse($datasets as $d)
        <section class="data-item">
            <h2><a href="{{ route('data.show', $d->slug) }}">{{ $d->title }}</a></h2>
            @if($d->summary)<p>{{ \Illuminate\Support\Str::limit($d->summary, 240) }}</p>@endif
            <p class="byline">Source: {{ $d->source_name }} · {{ number_format($d->row_count) }} rows · updated {{ $d->updated_at->format('j F Y') }}</p>
        </section>
    @empty
        <p>No datasets have been published yet.</p>
    @endforelse
</article>
@endsection
