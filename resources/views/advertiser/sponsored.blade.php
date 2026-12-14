@extends('layouts.advertiser')
@section('title', 'Sponsored articles')
@section('content')
<div class="admin-heading"><div><div class="kicker">Advertiser portal</div><h1>Sponsored articles</h1>
    <p>Propose an article you would like to sponsor. Our editors decide whether to publish it and may edit it. Anything published is clearly labelled “Sponsored”, names your company as the sponsor, and says that our journalists were not involved. Links in it are marked as paid links for search engines.</p></div></div>

<form method="post" action="{{ route('advertiser.sponsored.store') }}" class="panel">
    @csrf
    <h2>New request</h2>
    <label>Proposed headline<input name="title" maxlength="200" required value="{{ old('title') }}"></label>
    <label>Text (at least a few paragraphs)<textarea name="body" rows="10" minlength="200" maxlength="30000" required>{{ old('body') }}</textarea></label>
    <label>Link to your website (https://, optional)<input type="url" name="link_url" maxlength="2048" value="{{ old('link_url') }}"></label>
    @if($campaigns->isNotEmpty())
        <label>Part of campaign (optional)<select name="campaign_id"><option value="">None</option>@foreach($campaigns as $c)<option value="{{ $c->id }}" @selected((int) old('campaign_id') === $c->id)>{{ $c->name }}</option>@endforeach</select></label>
    @endif
    <label>Notes for the editors (optional)<textarea name="notes" rows="2" maxlength="3000">{{ old('notes') }}</textarea></label>
    <button class="primary">Send request</button>
</form>

<section class="panel" aria-labelledby="sp-list">
    <h2 id="sp-list">Your requests</h2>
    @if($requests->isEmpty())
        <p>No requests yet.</p>
    @else
    <div class="table-scroll"><table>
        <thead><tr><th scope="col">Headline</th><th scope="col">Sent</th><th scope="col">Status</th><th scope="col"><span class="sr">Action</span></th></tr></thead>
        <tbody>@foreach($requests as $item)<tr>
            <td>{{ $item->title }}</td>
            <td>{{ $item->created_at->format('j M Y') }}</td>
            <td><span class="pill">{{ $item->statusLabel() }}</span>
                @if($item->status === 'declined' && $item->decline_reason)<br><span class="muted">Reason: {{ $item->decline_reason }}</span>@endif
                @if($item->statusLabel() === 'Published')<br><a href="{{ $item->article->url() }}">Read it on the site</a>@endif</td>
            <td>@if($item->status === 'submitted')<form method="post" action="{{ route('advertiser.sponsored.withdraw', $item->id) }}">@csrf<button>Withdraw</button></form>@endif</td></tr>@endforeach</tbody>
    </table></div>
    {{ $requests->links() }}
    @endif
</section>
@endsection
