@extends('layouts.public')
@section('title', 'Appeal a complaint decision | '.config('app.name'))
@section('robots', 'noindex,nofollow')
@section('content')
<article class="article-page">
    <h1>Appeal our decision</h1>
    <p class="standfirst">Complaint {{ $complaint->reference }} · our decision: {{ $complaint->statusLabel() }}.</p>
    @if($complaint->appealed_at)
        <p class="notice">Your appeal was received on {{ $complaint->appealed_at->format('j F Y') }}.@if($complaint->appeal_status && $complaint->appeal_status !== 'pending') Outcome: {{ \App\Models\Complaint::APPEAL_STATUSES[$complaint->appeal_status] }}.@endif</p>
    @else
        <p>A different editor from the one who decided will review the decision. Explain why you think it was wrong.</p>
        <form method="post" action="{{ $action }}">
            @csrf
            <label>Why should the decision be reviewed?<textarea name="appeal_text" rows="8" minlength="20" maxlength="5000" required>{{ old('appeal_text') }}</textarea></label>
            @error('appeal_text')<p class="error" role="alert">{{ $message }}</p>@enderror
            <button class="primary">Send appeal</button>
        </form>
    @endif
</article>
@endsection
