@extends('layouts.admin')
@section('title', 'Enquiry '.$enquiry->reference)
@section('content')
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.enquiries') }}">Audience / Enquiries</a></div><h1>{{ $enquiry->subject }}</h1><p>{{ $enquiry->reference }} · {{ $enquiry->categoryLabel() }} · received {{ $enquiry->created_at->format('Y-m-d H:i') }} UTC</p></div></div>
<div class="editor-grid">
    <article class="panel">
        <h2>Message</h2>
        <dl class="contact-list">
            <dt>From</dt><dd>{{ $enquiry->name ?? 'No name given' }}</dd>
            <dt>Reply to</dt><dd>@if($enquiry->email)<a href="mailto:{{ rawurlencode($enquiry->email) }}?subject={{ rawurlencode('Re: '.$enquiry->subject.' ['.$enquiry->reference.']') }}">{{ $enquiry->email }}</a>@else No email address given @endif</dd>
            @if($enquiry->article_url)
                <dt>Article</dt>
                <dd>@if($enquiry->internalArticleUrl())<a href="{{ $enquiry->internalArticleUrl() }}">{{ $enquiry->article_url }}</a>@else<span class="revision">{{ $enquiry->article_url }}</span> <span class="muted">(external address, shown as text)</span>@endif</dd>
            @endif
        </dl>
        <p class="preserve">{{ $enquiry->message }}</p>
        @if($enquiry->category === 'privacy')
            <p class="notice" role="note">Privacy request: answer without undue delay. Confirm the requester’s identity before disclosing or deleting anything, and record what was done in the note.</p>
        @elseif($enquiry->category === 'corrections')
            <p class="notice" role="note">Corrections request: assess it against the evidence. A published correction is added on the article’s edit page (Corrections and updates).</p>
        @endif
    </article>
    <form method="post" action="{{ route('admin.enquiries.update', $enquiry) }}" class="panel">
        @csrf @method('PUT')
        <h2>Handling</h2>
        <label>Status
            <select name="status">
                @foreach(\App\Models\Enquiry::STATUSES as $key => $label)
                    <option value="{{ $key }}" @selected($enquiry->status === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label>Internal note (staff only)
            <textarea name="internal_note" rows="6" maxlength="5000">{{ old('internal_note', $enquiry->internal_note) }}</textarea>
        </label>
        <button class="primary">Save</button>
        <p class="muted">@if($enquiry->handler) Last handled by {{ $enquiry->handler->name }} · {{ $enquiry->updated_at->format('Y-m-d H:i') }} UTC @endif @if($enquiry->closed_at) · closed {{ $enquiry->closed_at->format('Y-m-d') }} @endif</p>
    </form>
</div>
@endsection
