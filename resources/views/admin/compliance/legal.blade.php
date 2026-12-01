@extends('layouts.admin')
@section('title', 'Legal register')
@section('content')
<div class="admin-heading">
    <div><div class="kicker">Standards / Legal</div><h1>Legal register</h1>
        <p>Restricted. Defamation and takedown notices, copyright claims, court orders and regulator letters, with deadlines. Keep the documents in your own document store and link them here.</p></div>
    <a href="{{ route('admin.retention') }}">Data retention schedule →</a>
</div>
<details class="panel" @if($matters->isEmpty()) open @endif><summary><strong>Record a legal matter</strong></summary>
    <form method="post" action="{{ route('admin.legal.store') }}">@csrf @include('admin.compliance.partials.legal-fields', ['m' => null])<button class="primary">Record</button></form>
</details>
@foreach($matters as $m)
    <details class="panel" @if($m->isOverdue()) open @endif>
        <summary><strong>{{ $m->title }}</strong> <span class="muted">· {{ \App\Models\LegalMatter::TYPES[$m->type] }} · received {{ $m->received_on->format('j M Y') }}@if($m->deadline_on) · deadline {{ $m->deadline_on->format('j M Y') }}@endif · {{ \App\Models\LegalMatter::STATUSES[$m->status] }}</span>@if($m->isOverdue()) <span class="pill">Deadline passed</span>@endif</summary>
        <form method="post" action="{{ route('admin.legal.update', $m) }}">
            @csrf @method('put')
            @include('admin.compliance.partials.legal-fields', ['m' => $m])
            <label>Status<select name="status">@foreach(\App\Models\LegalMatter::STATUSES as $k => $label)<option value="{{ $k }}" @selected($m->status === $k)>{{ $label }}</option>@endforeach</select></label>
            <button>Save</button>
        </form>
    </details>
@endforeach
@endsection
