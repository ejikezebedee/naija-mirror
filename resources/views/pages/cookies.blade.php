@extends('layouts.public')
@section('title', 'Cookie settings | '.config('app.name'))
@section('description', 'The cookies and similar technologies this website uses, and the choices you can make.')
@section('canonical', route('cookies'))
@section('content')
<article class="article-page cookie-settings page-links">
    <h1>Cookie settings</h1>
    <p class="standfirst">We use necessary technologies to deliver and protect our website. Optional technologies, where enabled, are used only after you choose to allow them, and you can change your choice here at any time.</p>

    <section aria-labelledby="choices-title">
        <h2 id="choices-title" class="serif">Your choices</h2>
        @if($analytics)
            <p><strong>Analytics — optional.</strong> Helps us understand which reporting is read. Off unless you allow it.</p>
            <p id="consent-state" role="status" aria-live="polite" class="notice">Your current choice is shown here once the page has loaded.</p>
            <div class="consent-actions">
                <button type="button" data-consent-choice="reject">Essential only</button>
                <button type="button" data-consent-choice="accept">Allow analytics</button>
            </div>
            <noscript><p class="notice">Optional analytics can only run with JavaScript, so with JavaScript switched off nothing optional is loaded.</p></noscript>
        @else
            <p class="notice" role="note">This website does not currently use any optional cookies or similar technologies, such as advertising or third-party analytics, so there is nothing to switch on or off. If we introduce any, they will be listed here, switched off until you choose.</p>
        @endif
    </section>

    @include('pages.partials.visitor-stats')

    <section aria-labelledby="inventory-title">
        <h2 id="inventory-title" class="serif">What this website uses</h2>
        <h3>Strictly necessary — always active</h3>
        <p>Required for essential functions and security. They cannot be switched off here.</p>
        <div class="table-scroll">
            <table>
                <thead><tr><th scope="col">Name</th><th scope="col">Type and provider</th><th scope="col">Purpose</th><th scope="col">Duration</th></tr></thead>
                <tbody>
                    <tr><td><code>{{ $sessionCookie }}</code></td><td>Cookie, this website</td><td>Keeps your visit working and secure; protects forms</td><td>{{ intdiv($sessionMinutes, 60) }} hours after your last visit</td></tr>
                    <tr><td><code>XSRF-TOKEN</code></td><td>Cookie, this website</td><td>Protects forms against cross-site request forgery</td><td>{{ intdiv($sessionMinutes, 60) }} hours after your last visit</td></tr>
                    <tr><td><code>mirror-theme</code></td><td>Browser storage, this website</td><td>Remembers the light, dark or system appearance, only if you choose one</td><td>Until you clear your browser’s site data</td></tr>
                    @if(\App\Support\Shop::enabled())<tr><td><code>nm-currency</code></td><td>Browser storage, this website</td><td>Remembers the currency you choose in the shop, only if you choose one</td><td>Until you clear your browser’s site data</td></tr>
                    @if(\App\Support\ShopSwitch::Suggest->isOn())<tr><td><code>nm-shop-searches</code></td><td>Browser storage, this website</td><td>Your last five searches in the shop, to offer them again. It stays in your browser. You can clear it or switch it off under the search field</td><td>Until you clear it</td></tr>@endif
                    <tr><td><code>nm-cart-count</code></td><td>Browser storage, this website</td><td>Remembers how many things are in your cart, to show the number beside “Your cart”</td><td>Until you clear your browser’s site data</td></tr>@endif
                    @if(\App\Support\Shop::enabled() && \App\Support\ShopSwitch::Baskets->isOn())<tr><td><code>{{ \App\Http\Middleware\KeepCart::COOKIE }}</code></td><td>Cookie, this website</td><td>Remembers what is in your cart, what you saved for later and your own designs, if you are not signed in. It is set only when you put something there, and it is encrypted</td><td>{{ \App\Http\Middleware\KeepCart::DAYS }} days after your last visit to your cart</td></tr>@endif
                    {{-- The service worker (public/sw.js); the number is its VERSION. --}}
                    <tr><td><code>mirror-offline-v1</code></td><td>Browser storage and a small helper script (service worker), this website</td><td>Keeps the page shown when there is no connection. It holds no stories and nothing about you</td><td>Until you clear your browser’s site data</td></tr>
                    @if($analytics)
                        <tr><td><code>mirror-consent-v1</code></td><td>Browser storage, this website</td><td>Remembers your choice on this page</td><td>Until you change it or clear it</td></tr>
                    @endif
                </tbody>
            </table>
        </div>

        @if($analytics)
            <h3>Analytics — optional</h3>
            <div class="table-scroll">
                <table>
                    <thead><tr><th scope="col">Name</th><th scope="col">Type and provider</th><th scope="col">Purpose</th><th scope="col">Duration</th></tr></thead>
                    <tbody>
                        <tr><td><code>_ga</code>, <code>_ga_…</code></td><td>Cookies, Google Analytics (Google)</td><td>Counting visits and how pages are used, with shortened IP addresses</td><td>Up to 2 years</td></tr>
                    </tbody>
                </table>
            </div>
        @endif

        <h3>Embedded videos</h3>
        <p>Videos from YouTube are not loaded until you press <strong>Play</strong> on a particular video. Pressing Play is your choice for that video only: it loads the player from youtube-nocookie.com, and Google may then store information on your device. Nothing from YouTube is loaded in advance, and nothing is remembered between videos.</p>
        <p>Videos from TikTok work the same way: nothing is loaded from TikTok until you press <strong>Play</strong> on a particular video. Pressing Play loads TikTok's player from tiktok.com for that video only, and TikTok may then store information on your device. Nothing from TikTok is loaded in advance, and nothing is remembered between videos.</p>
    </section>

    <p class="muted">More detail is in our <a href="{{ route('privacy') }}">privacy notice</a>.</p>
</article>
@endsection
