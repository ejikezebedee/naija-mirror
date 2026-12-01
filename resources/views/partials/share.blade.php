{{-- Share links: plain links to each service's own share page. No third-party scripts, buttons or
     tracking load with the page; a service only learns of the article if the reader clicks. --}}
@php($u = rawurlencode($article->url()))
@php($t = rawurlencode($article->title))
<nav class="share" aria-label="Share this article">
    <span class="kicker">Share</span>
    <button type="button" class="share-native" data-share data-share-title="{{ $article->title }}" data-share-url="{{ $article->url() }}" hidden>Share…</button>
    <a href="https://wa.me/?text={{ $t }}%20{{ $u }}" target="_blank" rel="noopener noreferrer" data-share-network="whatsapp">WhatsApp</a>
    <a href="https://www.facebook.com/sharer/sharer.php?u={{ $u }}" target="_blank" rel="noopener noreferrer" data-share-network="facebook">Facebook</a>
    <a href="https://x.com/intent/post?url={{ $u }}&amp;text={{ $t }}" target="_blank" rel="noopener noreferrer" data-share-network="x">X</a>
    <a href="https://www.linkedin.com/sharing/share-offsite/?url={{ $u }}" target="_blank" rel="noopener noreferrer" data-share-network="linkedin">LinkedIn</a>
    <a href="https://t.me/share/url?url={{ $u }}&amp;text={{ $t }}" target="_blank" rel="noopener noreferrer" data-share-network="telegram">Telegram</a>
    <a href="mailto:?subject={{ $t }}&amp;body={{ $u }}" data-share-network="email">Email</a>
    <button type="button" data-copy-link="{{ $article->url() }}">Copy link</button>
    <span class="share-status" role="status" aria-live="polite"></span>
</nav>
