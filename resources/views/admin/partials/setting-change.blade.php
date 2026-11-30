@php($change = $changes[$key] ?? null)
@if($change && $change['setting'])
    <p class="muted">
        Last changed {{ $change['setting']->updated_at?->format('Y-m-d H:i') }} UTC
        by {{ $change['setting']->editor?->name ?? 'the standard text installed with the website' }}
        · <a href="{{ route('admin.settings.history', $key) }}">History ({{ $change['revisions'] }} earlier {{ \Illuminate\Support\Str::plural('version', $change['revisions']) }})</a>
    </p>
@endif
