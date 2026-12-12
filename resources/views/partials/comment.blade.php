{{-- One published reader comment. Body escaped by Comment::bodyHtml(). --}}
<article class="comment" id="comment-{{ $comment->id }}">
    <p class="comment-meta"><strong>{{ $comment->display_name }}</strong> · <time datetime="{{ $comment->created_at->toAtomString() }}">{{ $comment->created_at->setTimezone($tz)->format('j M Y, H:i') }}</time></p>
    <div class="comment-body preserve">{!! $comment->bodyHtml() !!}</div>
    <div class="comment-actions">
        @if($canReply)
            <a href="{{ $article->url() }}?reply={{ $comment->id }}#comment-form" data-reply="{{ $comment->id }}" data-reply-name="{{ $comment->display_name }}">Reply<span class="sr"> to {{ $comment->display_name }}</span></a>
        @endif
        <details class="comment-report">
            <summary>Report<span class="sr"> comment by {{ $comment->display_name }}</span></summary>
            <form method="post" action="{{ route('comments.report', $comment) }}" data-pow-form @if($powBits ?? 0) data-pow-bits="{{ $powBits }}" @endif>
                @csrf
                <input type="hidden" name="form_token" value="{{ $commentToken ?? '' }}">
                <input type="hidden" name="pow" value="" data-pow>
                <div class="hp" aria-hidden="true"><label>Leave empty<input name="website" tabindex="-1" autocomplete="off"></label></div>
                <label>Why should a moderator look at this comment?
                    <select name="reason" required>
                        @foreach(\App\Models\CommentReport::REASONS as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                    </select>
                </label>
                <button type="submit">Send report</button>
            </form>
        </details>
    </div>
</article>
