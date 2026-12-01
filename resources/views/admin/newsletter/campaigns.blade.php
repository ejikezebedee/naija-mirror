@extends('layouts.admin')
@section('title', 'Newsletter issues')
@section('content')
<div class="admin-heading">
    <div><div class="kicker">Audience / Newsletter</div><h1>Newsletter issues</h1>
        <p>{{ number_format($confirmed) }} confirmed {{ $confirmed === 1 ? 'subscriber' : 'subscribers' }}. Issues go only to confirmed subscribers, each exactly once, through the site's own mail server, {{ \App\Models\NewsletterCampaign::PER_MINUTE }} a minute. No open or click tracking: visits from an issue show as source "Newsletter" in Audience analytics.</p></div>
    <div><a class="primary" href="{{ route('admin.newsletter.campaigns.create') }}">+ New issue</a> <a href="{{ route('admin.newsletter') }}">Subscribers →</a></div>
</div>
@if($campaigns->isEmpty())
    <div class="panel"><p>No issues yet.</p></div>
@else
<div class="table-scroll panel"><table>
    <thead><tr><th scope="col">Subject</th><th scope="col">Status</th><th scope="col">Sent</th><th scope="col">Failed</th><th scope="col">When</th></tr></thead>
    <tbody>
    @foreach($campaigns as $c)
        <tr><td><a href="{{ route('admin.newsletter.campaign', $c) }}">{{ $c->subject }}</a></td>
            <td><span class="pill">{{ \App\Models\NewsletterCampaign::STATUSES[$c->status] }}</span></td>
            <td>{{ number_format($c->sent_count) }}@if($c->recipients) / {{ number_format($c->recipients) }}@endif</td>
            <td>{{ $c->failed_count ?: '—' }}</td>
            <td>@if($c->started_at){{ $c->started_at->format('j M Y H:i') }} UTC @if($c->sender)· {{ $c->sender->name }}@endif @else draft, {{ $c->created_at->format('j M') }} @endif</td></tr>
    @endforeach
    </tbody>
</table></div>
@endif
@endsection
