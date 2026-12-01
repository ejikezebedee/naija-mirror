@extends('layouts.public')
@section('title', 'Report a problem | Accountability | '.config('app.name'))
@section('description', 'Tell The Naija Mirror about a public project or service near you. Our reporters check every report.')
@section('canonical', route('accountability.report'))
@push('head')<link rel="stylesheet" href="{{ asset('assets/politics.css') }}">@endpush
@section('content')
@php($A = \App\Support\Accountability::class)
@php($errorsBag = $errors->getBag('report'))
<article class="pol-page acc-page">
    <nav class="crumb" aria-label="Breadcrumb"><a href="{{ route('accountability') }}">Accountability</a> &rsaquo; <span>Report a problem</span></nav>
    <header class="section-hero"><p class="kicker">Community reports</p><h1>Report a problem</h1>
        <p class="standfirst">A road that stopped, a clinic without staff, a school that was never built? Tell our reporters.</p></header>

    @if(session('report'))<p class="notice" role="status" id="report-result" tabindex="-1">{{ session('report') }}</p>@endif
    @if($errorsBag->any())
        <div class="error" role="alert" id="report-errors" tabindex="-1"><strong>Please check the form:</strong><ul>@foreach($errorsBag->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>
    @endif

    <div class="notice">
        <p><strong>How we use your report.</strong> Nothing you send is published as it is. Our reporters check it independently (documents, officials, a visit) before anything appears on the site. Do not include other people's private details, and do not accuse a named person of a crime: describe what you saw. Your name and contact details are optional, are seen only by our newsroom, and are deleted after {{ \App\Models\CommunityReport::CONTACT_RETENTION_DAYS }} days. See our <a href="{{ route('privacy') }}">privacy notice</a>.</p>
    </div>

    <form method="post" action="{{ route('accountability.report.store') }}" class="acc-report-form">
        @csrf
        <label>What are you reporting? (a few words)<input name="title" maxlength="200" required value="{{ old('title') }}" placeholder="e.g. Work stopped on the Ikot Ekpene road"></label>
        <label>State<select name="state" required><option value="">Choose</option>@foreach($A::STATES as $key => $label)<option value="{{ $key }}" @selected(old('state') === $key)>{{ $label }}</option>@endforeach</select></label>
        <label>Local government area (optional)<input name="lga" maxlength="120" value="{{ old('lga') }}"></label>
        <label>Town, street or landmark (optional)<input name="place" maxlength="200" value="{{ old('place') }}"></label>
        @if($projects->isNotEmpty())
            <label>Is it about a project we already track? (optional)<select name="project_id"><option value="">No / not sure</option>@foreach($projects as $p)<option value="{{ $p->id }}" @selected((int) old('project_id', request('project')) === $p->id)>{{ \Illuminate\Support\Str::limit($p->title, 80) }} ({{ $p->state }})</option>@endforeach</select></label>
        @endif
        <label>What did you see? When? What is wrong?<textarea name="description" rows="7" minlength="20" maxlength="5000" required>{{ old('description') }}</textarea></label>
        <label>Your name (optional)<input name="reporter_name" maxlength="120" value="{{ old('reporter_name') }}" autocomplete="name"></label>
        <label>Phone or email, if a reporter may contact you (optional)<input name="contact" maxlength="200" value="{{ old('contact') }}"></label>
        <label class="hp" aria-hidden="true">Website<input name="website" tabindex="-1" autocomplete="off"></label>
        <label class="check"><input type="checkbox" name="understood" value="1" required @checked(old('understood'))> I have read how The Naija Mirror uses my report.</label>
        <button class="primary">Send to the newsroom</button>
    </form>
</article>
@endsection
