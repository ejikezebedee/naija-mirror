{{-- Opens the owner's YouTube channel with YouTube's own subscribe question. Nothing is shown until the channel is set. --}}
@if($subscribeUrl = \App\Support\Rooms::youtubeSubscribeUrl())
    <a class="yt-button" href="{{ $subscribeUrl }}" rel="noopener" target="_blank" data-area="YouTube subscribe"><svg viewBox="0 0 28 20" width="28" height="20" aria-hidden="true"><rect width="28" height="20" rx="5" fill="#fff"/><path d="M11 5.5v9l8-4.5z" fill="#b3121d"/></svg><span>Subscribe</span><span class="sr"> on YouTube (opens YouTube)</span></a>
@endif
