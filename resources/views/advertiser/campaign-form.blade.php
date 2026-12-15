@extends('layouts.advertiser')
@section('title', 'Book a campaign')
@section('content')
<div class="admin-heading">
    <div><div class="kicker">Advertiser portal / Campaigns</div><h1>Book a campaign</h1>
        <p>Choose when and where your adverts may appear and how much you want to spend. After saving, upload your adverts and send the campaign to us for approval. Our advertising team confirms the price with you before it runs.</p></div>
    <a href="{{ route('advertiser.dashboard') }}">← Your campaigns</a>
</div>
<form method="post" action="{{ route('advertiser.campaigns.store') }}" class="panel">
    @csrf
    <h2>Booking</h2>
    @include('advertiser.partials.campaign-fields')
    <button class="primary">Save as draft</button>
</form>
@endsection
