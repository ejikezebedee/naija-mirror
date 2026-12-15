{{-- Reader comments under an article. Plain text only (escaped; web addresses become nofollow links).
     Works without JavaScript; public/assets/comments.js adds the browser check, in-place replies and a character count. --}}
@php($powBits = app(\App\Services\Comments\CommentGuard::class)->powEnabled() ? app(\App\Services\Comments\CommentGuard::class)->powBits() : 0)
@php($commentsClosed = $commentsClosed ?? false)
@php($commentTotal = $commentTotal ?? $comments->count())
@php($baseUrl = $article->url())
<section class="comments wrap-narrow" id="comments" aria-labelledby="comments-title">
    <h2 id="comments-title">Reader comments <span class="comment-total">({{ number_format($commentTotal) }})</span></h2>

    @if(session('comment'))<p role="status" class="notice">{{ session('comment') }}</p>@endif

    <details class="house-rules">
        <summary>House rules and how moderation works</summary>
        <ul>
            <li>Be respectful. No abuse, threats, hate speech, harassment or discrimination.</li>
            <li>Stay on the subject of the story. No advertising, spam or repeated posts.</li>
            <li>Do not share anyone's personal information, including your own phone number, email or home address. If you are under 18, do not post anything that identifies you.</li>
            <li>Do not pretend to be someone else, and do not present rumours as fact.</li>
            <li>Your first comment is read by a moderator before it appears. After that your comments appear at once, unless they need a check (for example several links).</li>
            <li>Readers can report a comment. A comment reported by several readers is hidden until a moderator has looked at it. Moderators may remove comments and block commenters who break these rules. To dispute a decision, use the <a href="{{ route('complaints') }}">complaints page</a>.</li>
        </ul>
    </details>

    @if($commentTotal > 1)
        <nav class="comment-sort" aria-label="Sort comments">
            <span class="muted">Sort:</span>
            <a href="{{ $baseUrl }}#comments" @if($commentOrder === 'newest') aria-current="true" @endif>Newest first</a>
            <a href="{{ $baseUrl }}?comments=oldest#comments" @if($commentOrder === 'oldest') aria-current="true" @endif>Oldest first</a>
        </nav>
    @endif

    @if($comments->count())
        <ol class="comment-list">
            @foreach($comments as $comment)
                <li>
                    @include('partials.comment', ['comment' => $comment, 'canReply' => ! $commentsClosed])
                    @if($comment->replies->count())
                        <ol class="comment-replies" aria-label="Replies to {{ $comment->display_name }}">
                            @foreach($comment->replies as $reply)
                                <li>@include('partials.comment', ['comment' => $reply, 'canReply' => false])</li>
                            @endforeach
                        </ol>
                    @endif
                </li>
            @endforeach
        </ol>
        @if(method_exists($comments, 'links')){{ $comments->links() }}@endif
    @else
        <p class="muted">No comments yet.@unless($commentsClosed) Be the first to share a thought.@endunless</p>
    @endif

    @if($commentsClosed)
        <p class="notice" id="comment-form">Comments on this story are closed.</p>
    @else
        <h3 class="comment-form-title">Join the discussion</h3>
        @if(session('reader_hash'))
            <p class="reader-note">Signed in as a reader. Only your display name and comment will appear publicly. <a href="{{ route('reader') }}">My account</a></p>
        @else
            <p class="reader-note"><a href="{{ route('reader', ['story' => $article->slug]) }}">Sign in or join free</a> to remember your display name, or comment as a guest below.</p>
        @endif
        @if($errors->comment->any())
            <div role="alert" class="error" id="comment-errors"><ul>@foreach($errors->comment->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
        @endif
        <form method="post" action="{{ route('comments.store', $article->slug) }}" class="comment-form" id="comment-form"
              data-comment-form data-pow-form @if($powBits) data-pow-bits="{{ $powBits }}" @endif>
            @csrf
            <input type="hidden" name="form_token" value="{{ $commentToken }}">
            <input type="hidden" name="pow" value="" data-pow>
            <input type="hidden" name="parent_id" value="{{ $replyTo?->id }}" data-parent>
            <p class="replying" data-replying @if(! $replyTo) hidden @endif>
                Replying to <strong data-reply-label>{{ $replyTo?->display_name }}</strong> ·
                <a href="{{ $baseUrl }}#comment-form" data-cancel-reply>Cancel reply</a>
            </p>
            <label>Display name <span class="hint">(shown publicly; you do not have to use your real name)</span>
                <input name="display_name" maxlength="{{ config('comments.name_max') }}" required autocomplete="nickname" value="{{ old('display_name', session('reader_name')) }}" @if($errors->comment->has('display_name')) aria-invalid="true" @endif>
            </label>
            @unless(session('reader_hash'))
            <label>Email <span class="hint">(required, never shown or shared; we keep only a scrambled code of it, not the address, and never email you)</span>
                <input type="email" name="email" maxlength="255" required autocomplete="email" value="{{ old('email') }}" @if($errors->comment->has('email')) aria-invalid="true" @endif>
            </label>
            @endunless
            <label>Comment <span class="hint" id="comment-body-hint">(plain text, up to {{ number_format(config('comments.body_max')) }} characters; web addresses are shown as links)</span>
                <textarea name="body" rows="5" minlength="{{ config('comments.body_min') }}" maxlength="{{ config('comments.body_max') }}" required aria-describedby="comment-body-hint comment-count" data-count @if($errors->comment->has('body')) aria-invalid="true" @endif>{{ old('body') }}</textarea>
            </label>
            <p class="muted comment-count" id="comment-count" data-count-output hidden></p>
            <div class="hp" aria-hidden="true"><label>Leave empty<input name="website" tabindex="-1" autocomplete="off"></label></div>
            @if(app(\App\Services\Comments\TurnstileVerifier::class)->enabled())
                <div class="cf-turnstile" data-sitekey="{{ config('comments.turnstile.site_key') }}"></div>
                <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
            @endif
            <label class="check"><input type="checkbox" name="guidelines" value="1" required> I will follow the house rules and not share personal information.</label>
            <p class="muted" role="status" data-comment-status></p>
            <button class="primary" type="submit">Post comment</button>
        </form>
    @endif
</section>
<script src="{{ asset('assets/comments.js') }}?v={{ $assetVersion }}" defer></script>
