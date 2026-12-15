<?php

/*
| Advertising: payment providers and ad networks (owner brief 2026-12-14).
|
| Interfaces only. NOTHING here is switched on, no account has been opened and no key is stored: the site takes no
| card payments and loads no third-party advertising code. Choosing a provider, opening its account and switching it
| on are the owner's decisions. Even then, an ad network also needs a certified consent tool (readers say yes to
| advertising cookies first) and a Content-Security-Policy change; see docs/advertising/ADVERTISER-PORTAL.md.
|
| Keys, when one day authorised, go in the server's environment, never in this file or in git.
*/
return [
    'payments' => [
        // Which provider takes invoice payments online: null (none) until the owner chooses and authorises one.
        'provider' => null,
        'providers' => [
            'paystack' => App\Services\Payments\Providers\PaystackProvider::class,
            'flutterwave' => App\Services\Payments\Providers\FlutterwaveProvider::class,
            'stripe' => App\Services\Payments\Providers\StripeProvider::class,
        ],
    ],

    'networks' => [
        // Third-party ad networks that could fill unsold places one day. All off; see App\Services\Ads\Networks.
        'enabled' => [],
        'available' => [
            'adsense' => App\Services\Ads\Networks\AdSenseNetwork::class,
            'google_ad_manager' => App\Services\Ads\Networks\GoogleAdManagerNetwork::class,
        ],
    ],
];
