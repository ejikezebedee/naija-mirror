@extends('layouts.admin')
@section('title', 'Post a video')
@section('content')
<div class="admin-heading">
    <div>
        <div class="kicker">Editorial / Video</div>
        <h1>Post a video</h1>
        <p>Paste the link to a YouTube or TikTok video. The site fills in the headline from the video, and the story shows the video with a play button.</p>
    </div>
</div>

<form method="post" action="{{ route('admin.post-video.store') }}" class="panel" data-video-link-form data-lookup-url="{{ route('admin.post-video.lookup') }}">
    @csrf
    <label>Video link (YouTube or TikTok)
        {{-- type="text" (not "url"): the browser would refuse a link pasted without https:// or with the app's share text; the server checks it. --}}
        <input type="text" inputmode="url" name="video_url" required maxlength="500" value="{{ old('video_url') }}" placeholder="https://www.youtube.com/watch?v=… or https://www.tiktok.com/@name/video/…" autocomplete="off" autocapitalize="off" spellcheck="false" data-video-link-url>
    </label>
    <p class="muted" data-video-link-tiktok-note>For TikTok, use the link from the Share button or the address bar (tiktok.com/@name/video/…). A TikTok link without the account name (such as tiktok.com/embed/…) cannot fill in the headline, caption or picture: type the headline yourself.</p>
    {{-- Always in the page (empty until there is news): screen readers announce changes only in a live region they already know. --}}
    <div role="status" aria-live="polite" data-video-link-status></div>
    <div class="button-row">
        <button name="publish_action" value="lookup" formnovalidate data-video-link-lookup>Fill in from the link</button>
    </div>

    <label>Headline
        <input name="title" maxlength="200" value="{{ old('title') }}" data-video-link-title>
    </label>
    <p class="muted">Filled in with the video's title when the link is pasted. Change it as you like. If it stays empty, the video's own title is used. Type words here, not the link.</p>

    <label>Short text (optional)
        <textarea name="text" rows="4" maxlength="5000" data-video-link-text>{{ old('text') }}</textarea>
    </label>
    <p class="muted">A few words about the video. For a TikTok video, its caption is filled in here: change or remove it as you like. Plain text; leave a blank line between paragraphs. A credit line (“Video: ” and the channel or account name) is added below it.</p>

    <label>Section<select name="category_id" required>
        @foreach($categories as $c)<option value="{{ $c->id }}" @selected((string) old('category_id', $defaultCategory) === (string) $c->id)>{{ $c->parent ? $c->parent->name.' / ' : '' }}{{ $c->name }}</option>@endforeach
    </select></label>

    <div class="button-row">
        @if($canPublishNow)
            <button name="publish_action" value="publish" class="primary">Publish now</button>
        @else
            <button name="publish_action" value="review" class="primary">Send for review</button>
        @endif
        <button name="publish_action" value="draft">Save as draft</button>
    </div>
    <p class="muted">The video's picture becomes the story's photo when it can be copied safely. Readers see a play button: nothing loads from YouTube or TikTok until they press it. Only post videos you have the right to share. To change anything later, open the story in the editor.</p>
</form>
@endsection
