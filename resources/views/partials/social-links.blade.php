{{-- The publisher's profiles (Publisher settings, "Official profiles"), by name. Unknown addresses are left out. --}}
@php($profiles = [])
@foreach(preg_split('/\s+/', (string) \App\Models\Setting::get('publisher.same_as', ''), -1, PREG_SPLIT_NO_EMPTY) as $profileUrl)
    @php($profileHost = preg_replace('/^(www|m)\./', '', strtolower((string) parse_url($profileUrl, PHP_URL_HOST))))
    @php($profileName = ['x.com' => 'X', 'twitter.com' => 'X', 'facebook.com' => 'Facebook', 'instagram.com' => 'Instagram', 'tiktok.com' => 'TikTok', 'youtube.com' => 'YouTube', 'open.spotify.com' => 'Spotify', 't.me' => 'Telegram', 'whatsapp.com' => 'WhatsApp'][$profileHost] ?? null)
    @if($profileName && str_starts_with($profileUrl, 'https://'))@php($profiles[$profileName] = $profileUrl)@endif
@endforeach
@if($profiles !== [])
    <ul class="social-links" aria-label="Follow us">@foreach($profiles as $profileName => $profileUrl)<li><a href="{{ $profileUrl }}" rel="noopener me">{{ $profileName }}</a></li>@endforeach</ul>
@endif
