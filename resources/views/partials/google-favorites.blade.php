{{-- Google Search "favorites" (formerly "preferred sources"): a plain link in the address format and with the
     words Google gives to publishers (developers.google.com/search/docs/appearance/preferred-sources, read 2026-12-22).
     No Google script or logo: Google is contacted only when the reader clicks. --}}
@php($siteHost = (string) parse_url((string) config('app.url'), PHP_URL_HOST))
@if($siteHost !== '')
<p class="google-favorites"><a href="https://www.google.com/preferences/favorites?q={{ rawurlencode($siteHost) }}" target="_blank" rel="noopener noreferrer" aria-label="Add to favorites on Google: {{ config('app.name') }} (opens in a new tab)">Add to favorites on Google</a></p>
@endif
