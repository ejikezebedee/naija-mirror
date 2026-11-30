@extends('layouts.admin')
@section('title', 'Media library')
@section('content')
<div class="admin-heading"><div><div class="kicker">Editorial / Media</div><h1>Media library</h1><p>Uploads stay private until an editor approves them. Approved images are re-encoded with metadata removed.</p></div></div>
<div class="editor-grid">
    <div>
        <form class="filter panel" method="get">
            <label>Status<select name="status"><option value="">All</option>@foreach(['staging' => 'Awaiting approval', 'approved' => 'Approved', 'rejected' => 'Rejected'] as $v => $l)<option value="{{ $v }}" @selected($status === $v)>{{ $l }}</option>@endforeach</select></label>
            <button>Filter</button>
        </form>
        <div class="media-grid">
            @forelse($media as $m)
                <a class="media-card panel" href="{{ route('admin.media.edit', $m) }}">
                    @if($m->isPublic())
                        <img src="{{ $m->url(480) }}" alt="{{ $m->alt }}" width="480" height="{{ $m->heightFor(480) }}" loading="lazy">
                    @elseif($m->status === 'staging')
                        <img src="{{ route('admin.media.staging', $m) }}" alt="{{ $m->alt ?: 'Staged image awaiting details' }}" width="480" height="{{ $m->heightFor(480) }}" loading="lazy">
                    @endif
                    <span class="pill pill-{{ $m->status === 'approved' ? 'ok' : ($m->status === 'staging' ? 'wait' : 'archived') }}">#{{ $m->id }} · {{ ucfirst($m->status) }}</span>
                    <small>{{ $m->width }}×{{ $m->height }} · scan: {{ $m->scan_status }}</small>
                </a>
            @empty
                <p>No images yet.</p>
            @endforelse
        </div>
        {{ $media->links() }}
    </div>
    <form class="panel" method="post" action="{{ route('admin.media.store') }}" enctype="multipart/form-data">
        @csrf
        <h2>Upload an image</h2>
        <label>Image file (JPEG, PNG or WebP, up to {{ round(config('media.max_upload_kb') / 1024) }} MB)<input type="file" name="file" accept="image/jpeg,image/png,image/webp" required></label>
        <label>Alt text (describe the image for people who cannot see it)<input name="alt" maxlength="300"></label>
        <label>Caption<input name="caption" maxlength="500"></label>
        <label>Credit (photographer / agency)<input name="credit" maxlength="200"></label>
        <label>Licence / rights<input name="license" maxlength="200" placeholder="e.g. Staff photo; Licensed from …"></label>
        <label>Source URL (optional)<input type="url" name="source_url" maxlength="2048"></label>
        <button class="primary">Upload to staging</button>
        <p class="muted">Only use images you have the right to publish. Uploads are scanned for malware when a scanner is configured ({{ config('media.clamav.enabled') ? 'ClamAV enabled' : 'no scanner configured in this environment' }}).</p>
    </form>
</div>
@endsection
