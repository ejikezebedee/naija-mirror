{{-- In place of what only members may open. The headline, summary and picture above it stay public. --}}
<section class="members-gate" aria-labelledby="gate-title">
    <h2 id="gate-title">This {{ $article->isPodcast() ? 'episode' : ($article->featuredVideo() ? 'video' : 'story') }} is for members</h2>
    @if($article->members_until)<p>It opens for everyone on <time datetime="{{ $article->members_until->toAtomString() }}">{{ $article->members_until->setTimezone(config('site.display_timezone'))->format('j F Y, H:i') }} {{ config('site.display_timezone_label') }}</time>. Members have it now.</p>
    @else<p>Join to open it, and everything else kept for members.</p>@endif
    <p class="member-actions">
        <a class="member-join" href="{{ route('membership') }}">Become a member</a>
        @unless(session('reader_hash'))<a class="member-gift" href="{{ route('reader', ['story' => $article->slug]) }}">Already a member? Sign in</a>@endunless
    </p>
    <p class="muted">{{ implode(' or ', \App\Support\Members::plans()) }}.</p>
</section>
