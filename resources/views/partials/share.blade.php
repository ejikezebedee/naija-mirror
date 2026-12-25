{{-- Share links: plain links to each service's own share page. No third-party scripts, buttons or
     tracking load with the page; a service only learns of the article if the reader clicks.
     WhatsApp and "Copy for WhatsApp" carry the headline, the summary and the short link (ShortLink::message), so a
     group can read what the story says before anyone opens the link.
     Text-based shares (X, Telegram, email, copy, the device's share sheet) carry the short link
     /s/<code>; Facebook and LinkedIn only show a card, so they get the canonical address directly.
     The copy buttons need JavaScript (site.js) and stay hidden without it; the short link is shown as text. --}}
@php($canonical = $article->url())
@php($shareUrl = \App\Support\ShortLink::forSharing($article))
@php($hasShort = $shareUrl !== $canonical)
@php($s = rawurlencode($shareUrl))
@php($c = rawurlencode($canonical))
@php($title = \App\Support\ShortLink::headline($article))
@php($t = rawurlencode($title))
@php($message = \App\Support\ShortLink::message($article))
<nav class="share" aria-label="Share this story">
    <span class="kicker">Share</span>
    <button type="button" class="share-native" data-share data-share-title="{{ $title }}" data-share-text="{{ \App\Support\ShortLink::summary($article) }}" data-share-url="{{ $shareUrl }}" hidden>Share…</button>
    <a href="https://wa.me/?text={{ rawurlencode($message) }}" target="_blank" rel="noopener noreferrer" data-share-network="whatsapp" aria-label="Share on WhatsApp (opens in a new tab)">WhatsApp</a>
    <a href="https://www.facebook.com/sharer/sharer.php?u={{ $c }}" target="_blank" rel="noopener noreferrer" data-share-network="facebook" aria-label="Share on Facebook (opens in a new tab)">Facebook</a>
    <a href="https://x.com/intent/post?url={{ $s }}&amp;text={{ $t }}" target="_blank" rel="noopener noreferrer" data-share-network="x" aria-label="Share on X (opens in a new tab)">X</a>
    <a href="https://www.linkedin.com/sharing/share-offsite/?url={{ $c }}" target="_blank" rel="noopener noreferrer" data-share-network="linkedin" aria-label="Share on LinkedIn (opens in a new tab)">LinkedIn</a>
    <a href="https://t.me/share/url?url={{ $s }}&amp;text={{ $t }}" target="_blank" rel="noopener noreferrer" data-share-network="telegram" aria-label="Share on Telegram (opens in a new tab)">Telegram</a>
    <a href="mailto:?subject={{ $t }}&amp;body={{ $t }}%0A%0A{{ $s }}" data-share-network="email" aria-label="Share by email">Email</a>
    <button type="button" data-copy-link="{{ $message }}" data-copied="Copied. Paste it into your chat and wait for the picture before you send." hidden>Copy for WhatsApp</button>
    <button type="button" data-copy-link="{{ $shareUrl }}" hidden>{{ $hasShort ? 'Copy short link' : 'Copy link' }}</button>
    @if($hasShort)<span class="share-short">Short link: <code>{{ \App\Support\ShortLink::display($shareUrl) }}</code></span>@endif
    <span class="share-status" role="status" aria-live="polite"></span>
</nav>
