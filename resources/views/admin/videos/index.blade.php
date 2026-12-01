@extends('layouts.admin')
@section('title', 'Videos')
@section('content')
<div class="admin-heading">
    <div><div class="kicker">Media / Video studio</div><h1>Videos</h1>
        <p>Upload a video; it is converted for the web (720p MP4, location data removed) in a few minutes. Add captions, have an editor approve it, then put it in a story with a line containing only its code, for example <code>[video:3]</code>.</p></div>
</div>
<section class="panel" aria-labelledby="video-upload">
    <h2 id="video-upload">Upload a video</h2>
    <form data-video-upload data-chunk-url="{{ route('admin.videos.chunk') }}" data-chunk-bytes="{{ (int) config('media.video_chunk_kb') * 1024 }}" data-max-bytes="{{ \App\Services\Media\VideoIngestor::maxBytes() }}">
        <label>Title<input name="title" maxlength="200" placeholder="What the video shows"></label>
        <label>Video file (MP4, MOV or WebM; up to {{ \App\Services\Media\VideoIngestor::maxLabel() }} and {{ intdiv((int) config('media.max_video_seconds'), 60) }} minutes)<input type="file" accept="video/mp4,video/quicktime,video/webm,.mp4,.mov,.webm,.m4v" required></label>
        <progress max="100" value="0" hidden aria-label="Upload progress"></progress>
        <p data-upload-status role="status" class="notice" hidden></p>
        <p data-needs-js class="error">Uploading videos needs JavaScript, because the file is sent in small parts. Turn JavaScript on and reload this page.</p>
        <button class="primary" disabled>Upload video</button>
    </form>
</section>
@if($videos->isNotEmpty())
<div class="table-scroll panel"><table>
    <thead><tr><th scope="col">Video</th><th scope="col">Status</th><th scope="col">Length</th><th scope="col">Captions</th><th scope="col">For stories</th><th scope="col">Uploaded</th></tr></thead>
    <tbody>@foreach($videos as $v)<tr>
        <td><a href="{{ route('admin.videos.show', $v) }}">{{ $v->title }}</a></td>
        <td>{{ \App\Models\Video::STATUSES[$v->status] ?? $v->status }}</td>
        <td>{{ $v->durationLabel() }}</td>
        <td>{{ $v->captions->map->label()->join(', ') ?: ($v->no_speech ? 'No speech' : 'None') }}</td>
        <td>@if($v->embeddable())<code>{{ $v->embedCode() }}</code>@else<span class="muted">{{ $v->missing() }}</span>@endif</td>
        <td>{{ $v->uploader?->name ?? '—' }}, {{ $v->created_at->diffForHumans() }}</td>
    </tr>@endforeach</tbody>
</table></div>
@endif
@endsection
