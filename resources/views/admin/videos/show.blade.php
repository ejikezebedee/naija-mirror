@extends('layouts.admin')
@section('title', $video->title)
@section('content')
<div class="admin-heading">
    <div><div class="kicker">Media / Video studio</div><h1>{{ $video->title }}</h1>
        <p><span class="pill">{{ \App\Models\Video::STATUSES[$video->status] ?? $video->status }}</span>
            {{ $video->durationLabel() }} · {{ $video->width }}×{{ $video->height }} · {{ number_format($video->size / 1048576, 1) }} MB
            · uploaded by {{ $video->uploader?->name ?? '—' }} {{ $video->created_at->diffForHumans() }}
            @if($video->isApproved()) · <strong>approved</strong>@endif</p></div>
    <a href="{{ route('admin.videos') }}">← All videos</a>
</div>

@if($video->status === 'processing')
    <div class="notice" role="status">Checking (virus scan) and converting for the web. This usually takes a few minutes; reload this page to check.</div>
@elseif($video->status === 'failed')
    <div class="error" role="alert">{{ $video->error }}
        @if($canApprove && $video->source_path !== null)<form method="post" action="{{ route('admin.videos.retry', $video) }}">@csrf<button>Try converting again</button></form>@endif</div>
@endif

<div class="editor-grid">
    <div>
        @if($preview)<section class="panel" aria-label="Preview">{!! $preview !!}</section>@endif
        <section class="panel" aria-labelledby="v-story">
            <h2 id="v-story">In stories</h2>
            @if($video->embeddable())
                <p>Put a line with only <code>{{ $video->embedCode() }}</code> in a story where the video should appear.</p>
            @else
                <p class="muted">Not yet: {{ $video->missing() }}.</p>
            @endif
            @if($canApprove && $video->isReady())
                @if($video->isApproved())
                    <form method="post" action="{{ route('admin.videos.withdraw', $video) }}">@csrf<button>Withdraw approval</button></form>
                @else
                    <form method="post" action="{{ route('admin.videos.approve', $video) }}">@csrf<button class="primary">Approve for stories</button></form>
                @endif
            @endif
        </section>
    </div>
    <div>
        <section class="panel" aria-labelledby="v-captions">
            <h2 id="v-captions">Captions</h2>
            <ul class="plain-list">@forelse($video->captions as $c)<li>{{ $c->label() }}
                @if($canEdit)<form method="post" action="{{ route('admin.videos.captions.destroy', [$video, $c]) }}" class="inline-form">@csrf @method('delete')<button class="link-button">Remove</button></form>@endif</li>
                @empty<li class="muted">No captions yet.</li>@endforelse</ul>
            @if($canEdit)
            <form method="post" action="{{ route('admin.videos.captions.store', $video) }}" enctype="multipart/form-data">@csrf
                <label>Language<select name="language">@foreach(\App\Models\Video::LANGUAGES as $code => $name)<option value="{{ $code }}">{{ $name }}</option>@endforeach</select></label>
                <label>Caption file (.vtt or .srt, up to 512 KB)<input type="file" name="captions" accept=".vtt,.srt,text/vtt" required></label>
                <button>Add captions</button>
            </form>
            @endif
        </section>
        @if($canEdit)
        <details class="panel" @if($errors->any()) open @endif><summary><strong>Details</strong></summary>
            <form method="post" action="{{ route('admin.videos.update', $video) }}">@csrf @method('put')
                <label>Title<input name="title" maxlength="200" required value="{{ old('title', $video->title) }}"></label>
                <label>Caption shown under the video<input name="caption" maxlength="500" value="{{ old('caption', $video->caption) }}"></label>
                <label>Credit<input name="credit" maxlength="200" value="{{ old('credit', $video->credit) }}" placeholder="e.g. Video: Ada Obi / The Naija Mirror"></label>
                <label class="check"><input type="hidden" name="no_speech" value="0"><input type="checkbox" name="no_speech" value="1" @checked($video->no_speech)> This video has no speech (captions not needed)</label>
                <button>Save</button>
            </form>
        </details>
        @endif
        @if($canApprove)
            <form method="post" action="{{ route('admin.videos.destroy', $video) }}">@csrf @method('delete')<button>Delete video</button></form>
        @endif
    </div>
</div>
@endsection
