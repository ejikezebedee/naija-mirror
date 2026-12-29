@extends('layouts.admin')
@php($isPodcast = old('kind', $article->kind?->value) === 'podcast')
{{-- The "Add a source" form below sends _source_form: when it is refused, its typed values come back to it, never to the
     article's own fields (final review of f0f844a: a source title must never fill the Headline). --}}
@php($sourceOld = old('_source_form') === '1')
@section('title', $article->exists ? 'Edit: '.$article->title : ($isPodcast ? 'New podcast episode' : 'New article'))
@section('content')
<div class="admin-heading">
    <div>
        <div class="kicker">Editorial / Composer</div>
        <h1>{{ $article->exists ? ($isPodcast ? 'Edit podcast episode' : 'Edit article') : ($isPodcast ? 'New podcast episode' : 'New article') }}</h1>
        @if($article->exists)<p>@include('admin.partials.status', ['article' => $article]) · Revision {{ $article->revision }} · by {{ $article->author->name }}</p>@endif
    </div>
    @if($article->exists)
        <div class="actions">
            <a href="{{ route('admin.preview', $article) }}">Private preview</a> ·
            <a href="{{ route('admin.revisions', $article) }}">Revisions</a>
            @if($article->isVisible()) · <a href="{{ $article->url() }}">View live ↗</a>@endif
            @if($canEdit && ! $article->embargo_until?->isFuture())
                <form method="post" action="{{ route('admin.share', $article) }}" class="inline">@csrf<button class="link-button">Create 48-hour preview link</button></form>
            @endif
            @include('admin.articles._site-buttons')
            @include('admin.articles._site-forms')
        </div>
    @endif
</div>

@if($article->exists)
<section class="panel workflow" aria-labelledby="workflow-title">
    <h2 id="workflow-title">Review and approval</h2>
    @if($approval)
        <p class="pill pill-ok">Approved by {{ $approval->user->name }} on {{ $approval->created_at->format('Y-m-d H:i') }} UTC for this exact version.</p>
        @if($canPublish && ! $article->status->isPublicState())<p class="muted">An editor can now set the status to Published or Scheduled without changing the content.</p>@endif
    @else
        <p>This version has <strong>not</strong> been approved. {{ config('newsroom.independent_approval') ? 'Approval must come from an editor who did not write or change this version.' : '' }} Any change to the headline, standfirst, body, type, section, SEO title or description, tags, source records, illustration, lead image or episode audio needs a fresh approval before first publication.</p>
    @endif
    @if($canApprove)
        <form method="post" action="{{ route('admin.review', $article) }}" class="review-form">
            @csrf
            <input type="hidden" name="version" value="{{ $article->revision }}">
            <label>Note to the author (required when requesting changes)<textarea name="note" rows="2" maxlength="3000"></textarea></label>
            <div class="button-row">
                <button name="decision" value="approved" class="primary">Approve this version</button>
                <button name="decision" value="changes_requested">Request changes</button>
            </div>
        </form>
    @endif
    @if($article->approvals->isNotEmpty())
        <details><summary>Review history ({{ $article->approvals->count() }})</summary>
            <ul class="plain-list">
                @foreach($article->approvals as $decision)
                    <li>{{ $decision->created_at->format('Y-m-d H:i') }} UTC · {{ $decision->user->name }} · <strong>{{ $decision->decision === 'approved' ? 'Approved' : 'Changes requested' }}</strong>@if($decision->note): <span class="preserve">{{ $decision->note }}</span>@endif</li>
                @endforeach
            </ul>
        </details>
    @endif
</section>
@endif

@unless($canEdit)
    <div class="notice" role="note">You can view this article but not edit it in its current state.</div>
@endunless

<form method="post" action="{{ $article->exists ? route('admin.update', $article) : route('admin.store') }}" id="article-form" enctype="multipart/form-data">
    @csrf
    @if($article->exists)@method('PUT')<input type="hidden" name="version" value="{{ $article->revision }}">@endif
    <fieldset @disabled(! $canEdit) class="bare">
    <div class="editor-grid">
        <div class="panel">
            <h2>{{ $isPodcast ? 'Episode' : 'Article content' }}</h2>
            <label>{{ $isPodcast ? 'Episode title' : 'Headline' }}<input name="title" required maxlength="200" value="{{ $sourceOld ? $article->title : old('title', $article->title) }}" data-count="200"></label>
            <label>{{ $isPodcast ? 'Short summary (shown in podcast apps and on the site)' : 'Standfirst / summary' }}<textarea name="excerpt" required maxlength="500" rows="3" data-count="500">{{ old('excerpt', $article->excerpt) }}</textarea></label>
            <fieldset class="podcast-fields" id="podcast" data-podcast-fields @unless($isPodcast) hidden @endunless>
                <legend>Episode audio</legend>
                @if($article->audio)
                    <figure class="audio-current">
                        <audio controls preload="metadata" src="{{ $article->audio->url() }}"></audio>
                        <figcaption>Attached: {{ $article->audio->original_name }} · {{ $article->audio->formatLabel() }} · {{ $article->audio->durationLabel() }} · {{ $article->audio->sizeLabel() }}</figcaption>
                    </figure>
                @endif
                @can('media.upload')
                    <label>{{ $article->audio ? 'Replace with another audio file' : 'Audio file' }} (MP3 or M4A, up to {{ \App\Services\Media\AudioIngestor::maxLabel() }})
                        <input type="file" name="audio_file" accept=".mp3,.m4a,audio/mpeg,audio/mp4,audio/x-m4a" aria-describedby="audio-help"
                            data-audio-file data-chunk-url="{{ $audioChunkUrl }}" data-chunk-bytes="{{ (int) config('media.audio_chunk_kb') * 1024 }}" data-max-bytes="{{ \App\Services\Media\AudioIngestor::maxBytes() }}">
                    </label>
                    <p class="muted" id="audio-help">Choose the finished episode. It uploads when you press “Publish now” or “Save draft”: large files take a few minutes, so keep this page open until the confirmation appears. The file is checked for viruses. If you uploaded the same file before, that copy is used.</p>
                @endcan
                @if($audioChoices->isNotEmpty())
                    <label>Or use an audio file that is already uploaded<select name="audio_id" data-audio-id><option value="">No audio file</option>
                        @foreach($audioChoices as $a)<option value="{{ $a->id }}" @selected((string) old('audio_id', $article->audio_id) === (string) $a->id)>#{{ $a->id }} · {{ \Illuminate\Support\Str::limit($a->original_name, 50) }} · {{ $a->durationLabel() }} · {{ $a->created_at->format('Y-m-d') }}</option>@endforeach
                    </select></label>
                @else
                    <input type="hidden" name="audio_id" value="{{ old('audio_id', $article->audio_id) }}" data-audio-id>
                @endif
                <div class="field-pair">
                    <label>Episode number (optional)<input type="number" name="episode_number" min="1" max="99999" inputmode="numeric" value="{{ old('episode_number', $article->episode_number) }}"></label>
                    <label>Season (optional)<input type="number" name="season_number" min="1" max="9999" inputmode="numeric" value="{{ old('season_number', $article->season_number) }}"></label>
                </div>
                <label class="check"><input type="checkbox" name="explicit" value="1" @checked(old('explicit', $article->explicit))> Explicit (strong language or adult themes; podcast apps show a label)</label>
                <div class="upload-progress" data-upload-progress hidden><progress max="100" value="0" aria-label="Audio upload progress"></progress></div>
            </fieldset>
            @php($format = old('body_format', $article->body_format ?? 'markdown'))
            @if($format === 'text')
                <label>Body format
                    <select name="body_format"><option value="text" selected>Plain paragraphs (legacy)</option><option value="markdown">Structured formatting</option></select>
                </label>
            @else
                <input type="hidden" name="body_format" value="markdown">
            @endif
            <div class="composer" data-composer data-preview-url="{{ route('admin.render-preview') }}" data-picker-url="{{ route('admin.media.picker') }}">
                <div class="toolbar" role="toolbar" aria-label="Formatting" hidden>
                    <button type="button" data-insert="h2">Heading</button>
                    <button type="button" data-insert="h3">Subheading</button>
                    <button type="button" data-insert="bold">Bold</button>
                    <button type="button" data-insert="italic">Italic</button>
                    <button type="button" data-insert="link">Link</button>
                    <button type="button" data-insert="quote">Quote</button>
                    <button type="button" data-insert="list">List</button>
                    <button type="button" data-insert="image">Image…</button>
                    <button type="button" data-insert="video">Video…</button>
                    <button type="button" data-insert="rule">Divider</button>
                    <button type="button" data-toggle-preview aria-pressed="false">Preview</button>
                </div>
                <label>{{ $isPodcast ? 'Show notes (what the episode is about, guests, links)' : 'Article body' }}
                    <textarea name="body" required maxlength="100000" rows="22" data-body>{{ old('body', $article->body) }}</textarea>
                </label>
                <div class="composer-preview article-body" data-preview hidden aria-live="polite"></div>
                <dialog data-picker class="picker"><form method="dialog"><h3>Insert an approved image</h3><input type="search" data-picker-search placeholder="Search alt text or caption" aria-label="Search images"><div class="picker-grid" data-picker-results></div><button value="cancel">Close</button></form></dialog>
                <details class="help"><summary>Formatting guide</summary>
                    <p>Separate paragraphs with a blank line. <code>## Heading</code>, <code>### Subheading</code>, <code>**bold**</code>, <code>_italic_</code>, <code>[link text](https://…)</code>, <code>&gt; quotation</code>, <code>- list item</code>, <code>---</code> divider. Images: <code>![alt text](media:12 "Caption")</code> using approved library images only. Video: a YouTube link on a line of its own. HTML is not allowed and will be shown as text.</p>
                </details>
            </div>
            <label>Additional source notes (free text, shown under “Sources”)<textarea name="sources" maxlength="12000" rows="4">{{ old('sources', $article->sources) }}</textarea></label>
            @php($isPublic = $article->status?->isPublicState() ?? false)
            <div class="button-row" id="save-actions">
                @if($isPublic)
                    <button class="primary">Save changes</button>
                @else
                    <button name="publish_action" value="draft">Save draft</button>
                    @if($canPublishNow ?? false)
                        <button name="publish_action" value="publish" class="primary">Publish now</button>
                    @endif
                @endif
            </div>
            <p class="notice" role="status" aria-live="polite" data-submit-status hidden></p>
            <p class="muted">
                @if($isPublic)
                    The article is public; saving updates it.
                @elseif($canPublishNow ?? false)
                    “Publish now” puts the article on the site straight away{{ config('newsroom.independent_approval') ? '' : ' and records your approval of this version' }}. “Save draft” keeps it private. Section, cover image and other options are on this page too.
                @else
                    “Save draft” keeps the article private. To submit it for review or schedule it, choose a workflow status under Publishing and use “Save with this status”.
                @endif
            </p>
        </div>
        <div>
            @if($article->football_format !== null)
                @php($facts = $article->deal())
                <div class="panel">
                    <h2>The transfer</h2>
                    <dl class="snapshot">
                        <dt>Kind of football story</dt><dd>{{ \App\Support\TransferMirror::FORMATS[$article->football_format][0] ?? $article->football_format }}</dd>
                        <dt>Readers see</dt><dd>{{ \App\Support\TransferMirror::SIGNS[$article->transferSign() ?? ''][0] ?? 'No sign' }}</dd>
                        @foreach($facts as $fact => $value)<dt>{{ \App\Support\TransferMirror::DEAL[$fact][0] }}</dt><dd>{{ $value }}</dd>@endforeach
                    </dl>
                    @if($article->transfer_status !== null || $facts !== [] || $article->football_format === \App\Support\TransferMirror::SEALED)
                        <label class="check"><input type="checkbox" name="remove_transfer" value="1" @checked(old('remove_transfer'))> Take the status and the facts of the transfer off this story when I save</label>
                        <p class="muted">They come with the story and cannot be written here, because “Deal sealed” needs its proof. Please correct the headline and the text too if they are wrong.</p>
                    @endif
                </div>
            @endif
            <div class="panel">
                <h2>Publishing</h2>
                <label>Section<select name="category_id" required>
                    @foreach($categories as $c)<option value="{{ $c->id }}" @selected((string) old('category_id', $article->category_id) === (string) $c->id)>{{ $c->parent ? $c->parent->name.' / ' : '' }}{{ $c->name }}</option>@endforeach
                </select></label>
                <label>Content type<select name="kind" data-kind-select>
                    @foreach(\App\Enums\ArticleKind::cases() as $k)<option value="{{ $k->value }}" @selected(old('kind', $article->kind?->value) === $k->value)>{{ $k->label() }}</option>@endforeach
                </select></label>
                <label>Sponsor (required for Sponsored content; shown to readers)<input name="sponsor" maxlength="120" value="{{ old('sponsor', $article->sponsor) }}"></label>
                <label class="check"><input type="checkbox" name="affiliate_links" value="1" @checked(old('affiliate_links', $article->affiliate_links))> Contains affiliate links (adds a disclosure and marks outgoing links nofollow)</label>
                @unless($article->ai_generated)
                    <label>Where the copy came from (agency or partner copy is labelled for readers)<select name="provenance">
                        <option value="" @selected(old('provenance', $article->provenance) === null || old('provenance', $article->provenance) === '')>Not stated (no label)</option>
                        @foreach(\App\Models\Article::PROVENANCES as $value => $label)<option value="{{ $value }}" @selected(old('provenance', $article->provenance) === $value)>{{ $label }}</option>@endforeach
                    </select></label>
                    <label>Agency or partner name (for agency or partner copy)<input name="provenance_source" maxlength="160" value="{{ old('provenance_source', $article->provenance_source) }}"></label>
                @endunless
                <label>Workflow status<select name="status">
                    @foreach($statuses as $s)<option value="{{ $s->value }}" @selected(old('status', $article->status?->value) === $s->value)>{{ $s->label() }}</option>@endforeach
                </select></label>
                <label>Publication time (UTC; required for Scheduled)<input type="datetime-local" name="publish_at" value="{{ old('publish_at', $article->publish_at?->format('Y-m-d\TH:i')) }}"></label>
                <label>Embargo until (UTC; optional)<input type="datetime-local" name="embargo_until" value="{{ old('embargo_until', $article->embargo_until?->format('Y-m-d\TH:i')) }}"></label>
                <label>Fallback illustration<select name="illustration"><option value="">None</option>
                    @foreach(\App\Models\Article::ILLUSTRATIONS as $s)<option @selected(old('illustration', $article->illustration) === $s)>{{ $s }}</option>@endforeach
                </select></label>
                <label>Topic tags (comma separated)<input name="tags" maxlength="500" value="{{ old('tags', $tagList) }}"></label>
                <label class="check"><input type="checkbox" name="featured" value="1" @checked(old('featured', $article->featured)) aria-describedby="featured-help"> Lead story on the homepage</label>
                @php($featuredUntil = $article->exists && $article->featured ? \App\Services\HomePage::featuredUntil($article) : null)
                <p class="muted" id="featured-help" data-featured-until>
                    @if($featuredUntil && $featuredUntil->isFuture())
                        Lead until {{ \App\Services\HomePage::displayTime($featuredUntil) }}, then automatic. Saving the story renews it.
                    @elseif($featuredUntil)
                        Lead expired {{ \App\Services\HomePage::displayTime($featuredUntil) }}; the homepage picks its lead automatically now. Save the story to make it lead again for {{ \App\Services\HomePage::choiceHours() }} hours.
                    @else
                        Leads the homepage for {{ \App\Services\HomePage::choiceHours() }} hours from saving, then automatic.
                    @endif
                    A lead chosen on the Front page screen comes first.
                </p>
                <label class="check"><input type="checkbox" name="indexable" value="1" @checked(old('indexable', $article->indexable))> Allow search indexing</label>
                <label class="check"><input type="checkbox" name="members_only" value="1" @checked(old('members_only', $article->members_only)) aria-describedby="members-help"> Members only</label>
                <label>Opens for everyone at (UTC; empty = stays for members)<input type="datetime-local" name="members_until" value="{{ old('members_until', $article->members_until?->format('Y-m-d\TH:i')) }}"></label>
                <p class="muted" id="members-help">The headline, summary and picture stay public. A YouTube video must be “Unlisted” there, or people can find it on YouTube.</p>
                <label class="check"><input type="checkbox" name="comments_enabled" value="1" @checked(old('comments_enabled', $article->comments_enabled))> Open for moderated comments</label>
                @if($article->exists && $article->comments_enabled)
                    @can('comments.close')
                        @php($threadClosed = \App\Models\CommentThread::isClosed($article))
                        <p class="muted">Discussion {{ $threadClosed ? 'closed: existing comments stay visible, no new ones' : 'open' }}. <button form="comment-thread-form" class="link-button">{{ $threadClosed ? 'Reopen comments' : 'Close comments (keep existing ones visible)' }}</button></p>
                    @endcan
                @endif
                <button>Save with this status</button>
            </div>
            <div class="panel" id="cover">
                <h2>Cover image</h2>
                @if($cover)
                    <figure class="cover-preview">
                        @if($cover->isPublic())
                            <img src="{{ $cover->url(480) }}" alt="{{ $cover->alt }}" width="480" height="{{ $cover->heightFor(480) }}">
                        @elseif($cover->status === 'staging')
                            <img src="{{ route('admin.media.staging', $cover) }}" alt="{{ $cover->alt }}" width="480" height="{{ $cover->heightFor(480) }}">
                        @endif
                        <figcaption>#{{ $cover->id }} · {{ $cover->isPublic() ? 'Approved' : 'Awaiting approval' }}@if(! $cover->isPublic()) · <a href="{{ route('admin.media.edit', $cover) }}">review in media library</a>@endif</figcaption>
                    </figure>
                    @if($article->kind === \App\Enums\ArticleKind::Sponsored && $cover->isNewsOnly())<p class="error">News only: not shown in a paid post. Choose another picture.</p>@endif
                @endif
                <label>Choose from the library<select name="lead_media_id"><option value="">No cover image</option>
                    @foreach($leadMedia as $m)<option value="{{ $m->id }}" @selected((string) old('lead_media_id', $article->lead_media_id) === (string) $m->id)>#{{ $m->id }} · {{ \Illuminate\Support\Str::limit($m->alt, 60) }}{{ $m->isPublic() ? '' : (($approvesOnSave ?? false) && $m->canBeApproved() ? ' (not yet approved: approved when you save)' : ' (awaiting approval)') }}</option>@endforeach
                </select></label>
                <p class="muted">Images already in the media library are listed here. Choose one rather than uploading the same file again.</p>
                @can('media.upload')
                    <details class="cover-upload" @if(! $article->lead_media_id || $errors->hasAny(['cover_file', 'cover_alt', 'cover_credit', 'cover_license', 'file'])) open @endif>
                        <summary>Or upload a new cover image</summary>
                        <label>Image (JPEG, PNG or WebP, up to {{ round(config('media.max_upload_kb') / 1024) }} MB; at least 1200 px wide is best)<input type="file" name="cover_file" accept="image/jpeg,image/png,image/webp"></label>
                        <label>Alt text (describe the image)<input name="cover_alt" maxlength="300" value="{{ old('cover_alt') }}" @if($coverDefaults ?? null) placeholder="Leave empty to use the headline" @endif></label>
                        <label>Caption (optional)<input name="cover_caption" maxlength="500" value="{{ old('cover_caption') }}"></label>
                        <label>Credit (photographer / agency)<input name="cover_credit" maxlength="200" value="{{ old('cover_credit', $coverDefaults['credit'] ?? '') }}"></label>
                        <label>Licence / rights<input name="cover_license" maxlength="200" value="{{ old('cover_license', $coverDefaults['license'] ?? '') }}" placeholder="e.g. Staff photo; Licensed from …"></label>
                        <p class="muted">Saved with the article. The file is scanned and re-encoded (location and camera data removed). @can('media.approve') Approved straight away when it passes every check. @else An editor approves it before the article can be published. @endcan Only use images you have the right to publish. If the same file is already in the library, that image is used.</p>
                    </details>
                @endcan
            </div>
            <div class="panel" id="video">
                <h2>Featured video</h2>
                <label>Video link (YouTube or TikTok, optional)<input type="text" inputmode="url" autocapitalize="off" spellcheck="false" name="video_url" maxlength="500" value="{{ old('video_url', $article->video_url) }}" placeholder="https://www.youtube.com/watch?v=… or https://www.tiktok.com/@name/video/…"></label>
                <p class="muted">Shown at the top of the article. Readers see a play button; nothing loads from YouTube or TikTok until they press it (YouTube plays in privacy-enhanced mode). TikTok short links (vm.tiktok.com/…) are opened for you. To place a YouTube video inside the text, put the YouTube link on a line of its own, or use the Video button in the toolbar.</p>
                @if($article->featuredVideo())<p class="muted">Current ({{ $article->featuredVideo()->platformName() }}): <a href="{{ $article->video_url }}" rel="noopener" target="_blank">{{ $article->video_url }}</a></p>@endif
            </div>
            <div class="panel">
                <h2>Search appearance</h2>
                <label>SEO title (optional)<input name="seo_title" maxlength="70" value="{{ old('seo_title', $article->seo_title) }}" data-count="{{ \App\Services\Seo\ArticleSeoInspector::titleBudget() }}"></label>
                <label>Meta description (optional)<textarea name="seo_description" maxlength="170" rows="3" data-count="{{ \App\Services\Seo\ArticleSeoInspector::DESCRIPTION_MAX }}">{{ old('seo_description', $article->seo_description) }}</textarea></label>
                <p class="muted">Falls back to the headline and standfirst.</p>
                <div class="serp-preview" data-serp-preview hidden aria-label="How the story may look in Google search" data-base="{{ preg_replace('#^https?://#', '', rtrim(config('app.url'), '/')) }}/news/" data-current-slug="{{ $article->slug }}" data-suffix="{{ \App\Services\Seo\ArticleSeoInspector::titleSuffix() }}" data-title-max="{{ \App\Services\Seo\ArticleSeoInspector::TITLE_MAX }}" data-description-max="{{ \App\Services\Seo\ArticleSeoInspector::DESCRIPTION_MAX }}" data-slug-max="{{ \App\Support\ArticleSlug::MAX_LENGTH }}">
                    <p class="muted">Search preview (Google may write its own text)</p>
                    <span class="serp-url" data-serp-url></span>
                    <span class="serp-title" data-serp-title></span>
                    <span class="serp-description" data-serp-description></span>
                </div>
                <label>Web address (optional)
                    <span class="slug-field"><span class="muted">{{ preg_replace('#^https?://#', '', rtrim(config('app.url'), '/')) }}/news/</span><input name="slug" maxlength="120" value="{{ old('slug', $article->slug) }}" placeholder="made from the headline if left empty" pattern="[A-Za-z0-9 \-]*" autocomplete="off" spellcheck="false"></span>
                </label>
                <p class="muted">A few words is enough, for example <em>opposition-joint-rallies</em>. Leave it empty and a short address is made from the headline. If you change it later, the old address keeps working and forwards readers to the new one.</p>
                @if($article->exists)<p class="muted">Current address: <a href="{{ $article->url() }}" target="_blank" rel="noopener">{{ $article->url() }}</a></p>@endif
                @if($article->exists)
                    <h3 id="search-checks">Search checks</h3>
                    @if($seoFindings === [])
                        <p class="muted">No search problems found in the saved version.</p>
                    @else
                        <ul class="checks" aria-labelledby="search-checks">@foreach($seoFindings as [$level, $message])<li class="check-{{ $level }}"><strong>{{ \App\Services\Seo\ArticleSeoInspector::label($level) }}</strong> · {{ $message }}</li>@endforeach</ul>
                    @endif
                    <p class="muted">Advice only, for the last saved version. These checks never stop or delay publishing. {{ \App\Services\Seo\ArticleSeoInspector::HOUSE_GUIDELINES_NOTE }}</p>
                @endif
            </div>
        </div>
    </div>
    </fieldset>
</form>
@if($article->exists && $article->comments_enabled)
    @can('comments.close')
        <form method="post" action="{{ route('admin.comments.close', $article) }}" id="comment-thread-form" hidden>@csrf @method('PUT')<input type="hidden" name="closed" value="{{ ($threadClosed ?? false) ? 0 : 1 }}"></form>
    @endcan
@endif

@if($article->exists)
<div class="editor-grid">
    <section class="panel" aria-labelledby="sources-title">
        <h2 id="sources-title">Source records</h2>
        <ol class="sources">
            @forelse($article->sourceRecords as $source)
                <li>
                    <strong>{{ $source->title }}</strong>@if($source->publisher) — {{ $source->publisher }}@endif
                    @if($source->url) · <a href="{{ $source->url }}" rel="noopener noreferrer">link</a>@endif
                    @if($source->outlet) · carried by {{ $source->outlet }}@endif
                    @if($source->public_url) · <a href="{{ $source->public_url }}" rel="noopener noreferrer">public copy</a>@endif
                    <span class="muted">({{ \App\Models\ArticleSource::TYPES[$source->source_type] }}@if($source->accessed_on), accessed {{ $source->accessed_on->format('Y-m-d') }}@endif)</span>
                    @if($source->isMarkedMovementSite())<span class="pill">On a movement's own website: never linked{{ $source->markedByRule() ? ' (by rule)' : ($source->isStaffMarked() ? ' (marked by staff)' : ' (older or newsroom mark, removable)') }}</span>@endif
                    @can('manageSources', $article)
                        @if(! $source->isMarkedMovementSite())
                            <form method="post" action="{{ route('admin.sources.movement-site', $source) }}" class="inline">@csrf @method('PATCH')<input type="hidden" name="on_movement_site" value="1"><button class="link-button">Mark as on a movement's own website</button></form>
                        @elseif(! $source->markedByRule() && ! $article->isVisible() && $approval === null)
                            <form method="post" action="{{ route('admin.sources.movement-site', $source) }}" class="inline">@csrf @method('PATCH')<input type="hidden" name="on_movement_site" value="0"><button class="link-button">Remove the movement-website mark</button></form>
                        @endif
                    @endcan
                    @if($source->isVerified())
                        <span class="pill pill-ok">Verified by {{ $source->verifier?->name ?? 'former staff' }}</span> <span class="muted">{{ $source->verification_note }}</span>
                    @else
                        @can('articles.verify-sources')
                            <form method="post" action="{{ route('admin.sources.verify', $source) }}" class="inline-form">@csrf<input name="verification_note" required maxlength="2000" placeholder="How was it verified?" aria-label="Verification note"><button>Mark verified</button></form>
                        @endcan
                    @endif
                    @if($canEdit && ! $article->isVisible())
                        <form method="post" action="{{ route('admin.sources.destroy', $source) }}" class="inline">@csrf @method('DELETE')<button class="link-button">Remove</button></form>
                    @endif
                </li>
            @empty
                <li class="muted">No source records yet.</li>
            @endforelse
        </ol>
        @can('manageSources', $article)
            <form method="post" action="{{ route('admin.sources.store', $article) }}" class="subform">
                @csrf
                <input type="hidden" name="_source_form" value="1">
                <h3 id="add-source">Add a source</h3>
                @if($sourceOld && $errors->any())
                    <div class="error"><p>The source was not added. What you typed is still below:</p><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
                @endif
                <label>Title or description<input name="title" required maxlength="255" value="{{ $sourceOld ? old('title') : '' }}"></label>
                <label>URL (optional)<input name="url" type="url" maxlength="2048" value="{{ $sourceOld ? old('url') : '' }}"></label>
                <label>Publisher or originator<input name="publisher" maxlength="160" value="{{ $sourceOld ? old('publisher') : '' }}"></label>
                <label>Type<select name="source_type">@foreach(\App\Models\ArticleSource::TYPES as $value => $label)<option value="{{ $value }}" @selected($sourceOld && old('source_type') === $value)>{{ $label }}</option>@endforeach</select></label>
                <label>Accessed on<input type="date" name="accessed_on" max="{{ now()->toDateString() }}" value="{{ $sourceOld ? old('accessed_on') : '' }}"></label>
                <label>Published on (optional)<input type="date" name="published_on" max="{{ now()->toDateString() }}" value="{{ $sourceOld ? old('published_on') : '' }}"></label>
                <fieldset>
                    <legend>Is this website run by a separatist or autonomist movement?</legend>
                    <label><input type="radio" name="on_movement_site" value="1" @checked($sourceOld && old('on_movement_site') === '1')> Yes, it is the movement's own website</label>
                    <label><input type="radio" name="on_movement_site" value="0" @checked($sourceOld && old('on_movement_site') === '0')> No, it is an independent or official website</label>
                </fieldset>
                <p class="muted">You must answer for a movement's statement, and for any source whose publisher names a movement (for example "Radio Biafra"), unless the website is already on our list of movement websites, is a shared website such as YouTube or Facebook, or is a known independent news outlet. We never guess from a name. Answer "Yes" for a website a movement runs (its radio, news or blog site): that website is then never linked, not this page, not any other page of it, and no public copy on it, and readers are told it is run by a movement. Answer "No" for an independent or official website, including an official statement about a movement: only this source is shown without a link. "Yes" is refused on a known independent news outlet's website. Leave it empty for any other source.</p>
                <p class="muted">For a movement's statement, which readers see without a link: the outlet that carried it (leave empty when it is the movement's own website), and a public copy on another website readers may follow (an official body, a court or UN document, or an independent outlet's page with the same words; never a movement's website).</p>
                <label>Carried by (optional)<input name="outlet" maxlength="160" value="{{ $sourceOld ? old('outlet') : '' }}"></label>
                <label>Public copy (optional)<input name="public_url" type="url" maxlength="2048" placeholder="https://" value="{{ $sourceOld ? old('public_url') : '' }}"></label>
                <button>Add source</button>
            </form>
        @endcan
    </section>

    <section class="panel" aria-labelledby="corrections-title">
        <h2 id="corrections-title">Corrections timeline</h2>
        <ol class="timeline">
            @forelse($article->corrections as $correction)
                <li><strong>{{ $correction->label() }}</strong> · {{ $correction->published_at->format('Y-m-d H:i') }} UTC<p class="preserve">{{ $correction->note }}</p></li>
            @empty
                <li class="muted">No corrections.</li>
            @endforelse
        </ol>
        @can('manageCorrections', $article)
            <form method="post" action="{{ route('admin.corrections.store', $article) }}" class="subform">
                @csrf
                <h3>Publish a correction or update</h3>
                <label>Type<select name="type">@foreach(\App\Models\Correction::TYPES as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</select></label>
                <label>Note shown to readers<textarea name="note" rows="3" maxlength="3000" required></textarea></label>
                <p class="muted">Corrections are public and permanent. Fix the text in the article as well.</p>
                <button>Publish correction</button>
            </form>
        @endcan
    </section>
</div>

@if($article->kind->value === 'fact-check')
    <section class="panel" aria-labelledby="factcheck-title">
        <h2 id="factcheck-title">Fact-check verdict</h2>
        @php($check = $article->factCheck)
        @if($check?->isSignedOff())
            <p class="pill pill-ok">Signed off by {{ $check->checker?->name }} on {{ $check->checked_at->format('Y-m-d H:i') }} UTC</p>
        @elseif($check)
            <p class="pill pill-wait">Verdict saved{{ $check->saver ? ' by '.$check->saver->name : '' }}, awaiting sign-off by someone else.</p>
            @can('factCheck', $article)
                <form method="post" action="{{ route('admin.factcheck.signoff', $article) }}" class="inline">@csrf<input type="hidden" name="verdict" value="{{ $check->fingerprint() }}"><button class="primary">Sign off verdict</button></form>
            @endcan
        @endif
        @error('verdict')<p role="alert" class="error">{{ $message }}</p>@enderror
        @php($mayEditVerdict = app(\App\Services\Editorial\ArticleWorkflow::class)->mayEditFactCheck(auth()->user(), $article))
        @if($check && ! $mayEditVerdict)
            {{-- Read-only for someone who may sign it off but not change it (on a public story only editors change it):
                 a sign-off is always of a verdict the signer has read (PR 88 review). --}}
            <dl class="subform">
                <dt>Claim</dt><dd>{{ $check->claim }}</dd>
                <dt>Who made the claim</dt><dd>{{ $check->claimant }}@if($check->claim_date), {{ $check->claim_date->format('j F Y') }}@endif</dd>
                @if($check->claim_url)<dt>Where the claim appeared</dt><dd><code>{{ $check->claim_url }}</code></dd>@endif
                <dt>Rating</dt><dd>{{ $check->rating->label() }}</dd>
                <dt>Explanation of the rating</dt><dd class="preserve">{{ $check->rating_explanation }}</dd>
            </dl>
        @endif
        @if($mayEditVerdict)
            <form method="post" action="{{ route('admin.factcheck.save', $article) }}" class="subform">
                @csrf @method('PUT')
                <label>Claim (quoted exactly)<textarea name="claim" rows="2" maxlength="2000" required>{{ old('claim', $check?->claim) }}</textarea></label>
                <label>Who made the claim<input name="claimant" maxlength="160" required value="{{ old('claimant', $check?->claimant) }}"></label>
                <label>Date of the claim<input type="date" name="claim_date" value="{{ old('claim_date', $check?->claim_date?->toDateString()) }}"></label>
                <label>Where the claim appeared (URL)<input type="url" name="claim_url" maxlength="2048" value="{{ old('claim_url', $check?->claim_url) }}"></label>
                <label>Rating<select name="rating">@foreach(\App\Enums\FactCheckRating::cases() as $r)<option value="{{ $r->value }}" @selected(old('rating', $check?->rating?->value) === $r->value)>{{ $r->label() }}</option>@endforeach</select></label>
                <label>Explanation of the rating<textarea name="rating_explanation" rows="4" maxlength="3000" required>{{ old('rating_explanation', $check?->rating_explanation) }}</textarea></label>
                <p class="muted">Saving changes clears any previous sign-off; readers see the verdict once a second person signs it off. You cannot sign off a verdict you saved.</p>
                <button>Save verdict</button>
            </form>
        @endif
    </section>
@endif

@if($article->kind->value === 'live')
    <section class="panel" aria-labelledby="live-admin-title">
        <h2 id="live-admin-title">Live updates</h2>
        @can('postLiveUpdate', $article)
            @if(! $article->live_ended_at)
                <form method="post" action="{{ route('admin.live.store', $article) }}" class="subform">
                    @csrf
                    <label>Headline (optional)<input name="headline" maxlength="200"></label>
                    <label>Update (same formatting as the body)<textarea name="body" rows="4" maxlength="10000" required></textarea></label>
                    <label class="check"><input type="checkbox" name="pinned" value="1"> Pin to top</label>
                    <button class="primary">Post update</button>
                </form>
                <form method="post" action="{{ route('admin.live.end', $article) }}" class="inline">@csrf<button>End live coverage</button></form>
            @else
                <p>Live coverage ended {{ $article->live_ended_at->format('Y-m-d H:i') }} UTC.</p>
            @endif
        @endcan
        <ol class="timeline">
            @foreach($article->liveUpdates as $update)
                <li>{{ $update->posted_at->format('H:i') }} UTC · {{ $update->author->name }}@if($update->pinned) · pinned @endif<br><strong>{{ $update->headline }}</strong> <span class="preserve">{{ \Illuminate\Support\Str::limit($update->body, 200) }}</span></li>
            @endforeach
        </ol>
    </section>
@endif
@endif
@endsection
