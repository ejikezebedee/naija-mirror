@extends('layouts.admin')
@section('title', 'History: '.$key)
@section('content')
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.settings') }}">Publisher settings</a></div><h1>History of {{ $key }}</h1><p>Earlier versions, newest first. To restore one, copy its text into the field on the settings page and save; that change is recorded here too.</p></div></div>
@if($current)
    <p class="muted">Current version saved {{ $current->updated_at?->format('Y-m-d H:i') }} UTC by {{ $current->editor?->name ?? 'the standard text installed with the website' }}.</p>
@endif
@forelse($revisions as $revision)
    <details class="panel">
        <summary>Version replaced {{ $revision->created_at?->format('Y-m-d H:i') }} UTC by {{ $revision->user?->name ?? 'an automated process' }}</summary>
        <pre class="revision">{{ is_scalar($revision->value) || $revision->value === null ? $revision->value : json_encode($revision->value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
    </details>
@empty
    <p>No earlier versions.</p>
@endforelse
{{ $revisions->links() }}
@endsection
