{{-- Plain links to each service's own share page, like partials/share for stories. Nothing loads from them before a click.
     The address in it is the product's own, never one with a visitor's search or partner in it. --}}
@php($u = rawurlencode($product->url()))
@php($t = rawurlencode($product->name))
<nav class="share product-share" aria-label="Share this product">
    <span class="kicker">Share</span>
    <button type="button" class="share-native" data-share data-share-title="{{ $product->name }}" data-share-text="{{ $product->summary }}" data-share-url="{{ $product->url() }}" hidden>Share…</button>
    <a href="https://wa.me/?text={{ $t }}%0A{{ $u }}" target="_blank" rel="noopener noreferrer" data-share-network="whatsapp" aria-label="Share on WhatsApp (opens in a new tab)">WhatsApp</a>
    <a href="https://www.facebook.com/sharer/sharer.php?u={{ $u }}" target="_blank" rel="noopener noreferrer" data-share-network="facebook" aria-label="Share on Facebook (opens in a new tab)">Facebook</a>
    <a href="https://x.com/intent/post?url={{ $u }}&amp;text={{ $t }}" target="_blank" rel="noopener noreferrer" data-share-network="x" aria-label="Share on X (opens in a new tab)">X</a>
    <a href="mailto:?subject={{ $t }}&amp;body={{ $t }}%0A%0A{{ $u }}" data-share-network="email" aria-label="Share by email">Email</a>
    <button type="button" data-copy-link="{{ $product->url() }}" hidden>Copy link</button>
    <span class="share-status" role="status" aria-live="polite"></span>
</nav>
