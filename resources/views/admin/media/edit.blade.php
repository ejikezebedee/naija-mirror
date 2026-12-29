@extends('layouts.admin')
@section('title', 'Image #'.$media->id)
@section('content')
<div class="admin-heading"><div><div class="kicker">Editorial / Media</div><h1>Image #{{ $media->id }}</h1><p><a href="{{ route('admin.media') }}">← Media library</a></p></div></div>
<div class="editor-grid">
    <div class="panel">
        @if($media->isPublic())
            <img src="{{ $media->url(1200) }}" alt="{{ $media->alt }}" width="{{ min(1200, $media->width) }}" height="{{ $media->heightFor(min(1200, $media->width)) }}">
            <p>Insert in an article with: <code>![{{ $media->alt }}](media:{{ $media->id }} "{{ $media->caption }}")</code></p>
        @elseif($media->status === 'staging')
            <img src="{{ route('admin.media.staging', $media) }}" alt="{{ $media->alt ?: 'Staged image' }}" width="{{ min(480, $media->width) }}" height="{{ $media->heightFor(min(480, $media->width)) }}">
        @else
            <p class="error">Rejected: {{ $media->rejection_reason }}</p>
        @endif
        @if($left_out !== [])
            <div class="notice" role="note">
                <p><strong>This photo may be used for news only.</strong> It is no longer shown in:</p>
                <ul>@foreach($left_out as $place)<li>{{ $place }}</li>@endforeach</ul>
                <p>Nothing was deleted or switched off. Choose another picture there.</p>
            </div>
        @endif
        <dl class="snapshot">
            <dt>Status</dt><dd>{{ ucfirst($media->status) }}@if($media->approver) · approved by {{ $media->approver->name }} {{ $media->approved_at->format('Y-m-d H:i') }} UTC @endif</dd>
            <dt>Uploaded</dt><dd>{{ $media->created_at->format('Y-m-d H:i') }} UTC by {{ $media->uploader->name }}</dd>
            <dt>Original</dt><dd>{{ $media->original_name }} · {{ $media->mime }} · {{ number_format($media->size / 1024) }} KB · {{ $media->width }}×{{ $media->height }}</dd>
            <dt>Malware scan</dt><dd>{{ $media->scan_status }} {{ $media->scan_detail ? '('.$media->scan_detail.')' : '' }}</dd>
            <dt>Derivatives</dt><dd>{{ collect($media->variants)->map(fn ($v) => $v['format'].' '.$v['width'].'w')->implode(', ') ?: 'none' }}</dd>
            @if($media->isNewsOnly())<dt>Use</dt><dd><strong>News only.</strong> Never in the shop, in adverts or in paid posts.</dd>@endif
            @if($media->taken_year)<dt>Taken in</dt><dd>{{ $media->taken_year }}</dd>@endif
            <dt>SHA-256</dt><dd><code>{{ $media->sha256 }}</code></dd>
        </dl>
    </div>
    <div>
        @if($media->status !== 'rejected')
        <form class="panel" method="post" action="{{ route('admin.media.update', $media) }}">
            @csrf @method('PUT')
            <h2>Details</h2>
            <label>Alt text<input name="alt" required maxlength="300" value="{{ old('alt', $media->alt) }}"></label>
            <label>Caption<input name="caption" maxlength="500" value="{{ old('caption', $media->caption) }}"></label>
            <label>Credit<input name="credit" required maxlength="200" value="{{ old('credit', $media->credit) }}"></label>
            <label>Licence / rights<input name="license" required maxlength="200" value="{{ old('license', $media->license) }}"></label>
            <label>Source URL<input type="url" name="source_url" maxlength="2048" value="{{ old('source_url', $media->source_url) }}"></label>
            <button>Save details</button>
        </form>
        @endif
        @if($media->status === 'staging')
            @can('media.approve')
                <div class="panel">
                    <h2>Approval</h2>
                    @if($media->canBeApproved())
                        <form method="post" action="{{ route('admin.media.approve', $media) }}">@csrf<button class="primary">Approve and publish image</button></form>
                    @else
                        <p class="muted">Approval needs alt text, credit, licence and a passed malware scan{{ ($media->scan_status === 'unavailable' && ! config('media.allow_unscanned')) ? ' (no scanner is configured; unscanned approval is disabled in this environment)' : '' }}.</p>
                    @endif
                    <form method="post" action="{{ route('admin.media.reject', $media) }}" class="subform">@csrf<label>Reason for rejection<input name="reason" required maxlength="500"></label><button>Reject and delete staged files</button></form>
                </div>
            @endcan
        @endif
    </div>
</div>
@endsection
