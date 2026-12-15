@extends('layouts.admin')
@section('title', 'Sponsored-article requests')
@section('content')
<div class="admin-heading">
    <div><div class="kicker">Commercial / Advertising</div><h1>Sponsored-article requests</h1>
        <p>Proposals from advertisers in the advertiser portal. Nothing here is published. An editor turns a request into a <strong>draft</strong> labelled “Sponsored” with the advertiser as sponsor; it then goes through review, approval and publication like every other story. Decline with a reason the advertiser will see.</p></div>
    <a href="{{ route('admin.ads') }}">← Advertising</a>
</div>
<section class="panel" aria-labelledby="sp-queue">
    <h2 id="sp-queue">Requests</h2>
    @forelse($requests as $item)
        <article class="ads-advertiser">
            <h3>{{ $item->title }}</h3>
            <p class="muted">{{ $item->advertiser->name }} · {{ $item->created_at->format('j M Y H:i') }} UTC @if($item->campaign) · campaign “{{ $item->campaign->name }}”@endif · <span class="pill">{{ $item->statusLabel() }}</span></p>
            <details><summary>Read the proposed text</summary>
                <p class="preserve">{{ $item->body }}</p>
                @if($item->link_url)<p>Link: {{ $item->link_url }}</p>@endif
                @if($item->notes)<p><strong>Notes:</strong> {{ $item->notes }}</p>@endif
            </details>
            @if($item->article)<p><a href="{{ route('admin.edit', $item->article) }}">Open the draft →</a></p>@endif
            @if($item->decline_reason)<p class="muted">Declined: {{ $item->decline_reason }}</p>@endif
            @if($item->status === 'submitted')
                <div class="filter">
                    @can('articles.create')
                    <form method="post" action="{{ route('admin.ads.sponsored.draft', $item) }}" class="filter">@csrf
                        <label>Section<select name="category_id" required><option value="">Choose</option>@foreach($sections as $s)<option value="{{ $s->id }}">{{ $s->parent ? $s->parent->name.' › ' : '' }}{{ $s->name }}</option>@endforeach</select></label>
                        <button class="primary">Create sponsored draft</button></form>
                    @endcan
                    <form method="post" action="{{ route('admin.ads.sponsored.decline', $item) }}" class="filter">@csrf<input name="reason" maxlength="500" placeholder="Reason for declining" aria-label="Reason for declining {{ $item->title }}"><button>Decline</button></form>
                </div>
            @endif
        </article>
    @empty
        <p>No requests yet.</p>
    @endforelse
    {{ $requests->links() }}
</section>
@endsection
