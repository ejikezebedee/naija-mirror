@extends('layouts.admin')
@section('title', 'Election result | Political database')
@push('head')<link rel="stylesheet" href="{{ asset('assets/politics.css') }}">@endpush
@section('content')
<div class="admin-heading">
    <div>
        <div class="kicker"><a href="{{ route('admin.politics.entity.edit', ['elections', $result->election_id]) }}">{{ $result->election->name }}</a></div>
        <h1>{{ $result->candidate_name }}</h1>
    </div>
</div>
<p>{{ $result->verified_at ? 'Verified '.$result->verified_at->format('Y-m-d H:i').' UTC' : 'Not verified, so hidden from readers.' }}</p>

@can('politics.manage')
    <form class="panel" method="post" action="{{ route('admin.politics.results.update', $result) }}">
        @csrf @method('PUT')
        @include('admin.politics.partials.result-fields', ['result' => $result])
        <p class="muted">Saving a change clears verification for this row.</p>
        <button class="primary">Save</button>
    </form>
@endcan
@can('politics.verify')
    @unless($result->verified_at)
        <form method="post" action="{{ route('admin.politics.results.verify', $result) }}">@csrf<button>Mark as verified</button></form>
    @endunless
@endcan
@endsection
