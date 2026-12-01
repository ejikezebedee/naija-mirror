You have a new assignment in The Naija Mirror newsroom.

{{ \App\Models\Assignment::TYPES[$assignment->type] ?? 'Assignment' }}: {{ $assignment->title }}
@if($assignment->due_at)
Deadline: {{ $assignment->due_at->format('j M Y, H:i') }} UTC
@endif
Priority: {{ \App\Models\Assignment::PRIORITIES[$assignment->priority] ?? $assignment->priority }}

Open it in the newsroom (sign-in required):
{{ $url }}
