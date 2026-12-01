@extends('layouts.admin')
@section('title', 'Confidential source')
@section('content')
<div class="admin-heading">
    <div><div class="kicker">Investigations · {{ $investigation->codename }}</div><h1>Confidential source</h1>
        <p>This reveal was recorded in the audit log. Do not copy it into notes, chats or email.</p></div>
    <a href="{{ route('admin.investigations.show', $investigation) }}">← Back to the investigation</a>
</div>
<section class="panel"><h2>{{ $evidence->title }}</h2><p class="preserve">{{ $evidence->source_ref }}</p></section>
@endsection
