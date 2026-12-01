Hello{{ $complaint->name ? ' '.$complaint->name : '' }},

@if($kind === 'received')
Thank you. We received your complaint, reference {{ $complaint->reference }}.

An editor will look into it and aims to reply within {{ \App\Models\Complaint::RESPONSE_DAYS }} days. If you need to add something, reply to this email quoting the reference.
@elseif($kind === 'decided')
We have looked into your complaint {{ $complaint->reference }}.

Our decision: {{ \App\Models\Complaint::STATUSES[$complaint->status] ?? $complaint->status }}

{{ $complaint->decision }}
@if($complaint->correction)

We published a correction on the article: {{ $complaint->article?->url() }}
@endif
@if($appealUrl)

If you disagree, you can ask for the decision to be reviewed by a different editor within {{ \App\Models\Complaint::APPEAL_DAYS }} days:
{{ $appealUrl }}
@endif
@else
A different editor reviewed the decision on your complaint {{ $complaint->reference }}.

Outcome: {{ \App\Models\Complaint::APPEAL_STATUSES[$complaint->appeal_status] ?? $complaint->appeal_status }}

{{ $complaint->appeal_decision }}

This completes our complaints process.
@endif

{{ config('app.name') }}
{{ route('corrections') }}
