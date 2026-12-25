{{-- Share row of a personal story: plain links, as partials/share for the news. Nothing loads from the services. --}}
@php($link = $story->url())
@php($u = rawurlencode($link))
@php($t = rawurlencode($story->title))
@php($message = '*'.str_replace('*', '', $story->title)."*\n\n".$story->teaser()."\n\nRead more: ".$link)
<nav class="share" aria-label="Share this story">
    <span class="kicker">Share</span>
    <button type="button" class="share-native" data-share data-share-title="{{ $story->title }}" data-share-text="{{ $story->teaser() }}" data-share-url="{{ $link }}" hidden>Share…</button>
    <a href="https://wa.me/?text={{ rawurlencode($message) }}" target="_blank" rel="noopener noreferrer" data-share-network="whatsapp" aria-label="Share on WhatsApp (opens in a new tab)">WhatsApp</a>
    <a href="https://www.facebook.com/sharer/sharer.php?u={{ $u }}" target="_blank" rel="noopener noreferrer" data-share-network="facebook" aria-label="Share on Facebook (opens in a new tab)">Facebook</a>
    <a href="https://x.com/intent/post?url={{ $u }}&amp;text={{ $t }}" target="_blank" rel="noopener noreferrer" data-share-network="x" aria-label="Share on X (opens in a new tab)">X</a>
    <a href="mailto:?subject={{ $t }}&amp;body={{ $t }}%0A%0A{{ $u }}" data-share-network="email" aria-label="Share by email">Email</a>
    <button type="button" data-copy-link="{{ $message }}" data-copied="Copied. Paste it into your chat and wait for the picture before you send." hidden>Copy for WhatsApp</button>
    <button type="button" data-copy-link="{{ $link }}" hidden>Copy link</button>
    <span class="share-status" role="status" aria-live="polite"></span>
</nav>
