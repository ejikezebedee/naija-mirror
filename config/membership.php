<?php

/*
| Membership payments. NOTHING takes real money until the owner has opened the Paystack account (chosen 2026-12-22), put
| its key on the server and authorised switching it on with MEMBERSHIP_GATEWAY=paystack. See docs/MEMBERSHIP-PAYMENTS.md. Keys go in the server's environment, never in this file or in git.
|
| "practice" is a pretend checkout for trying the pages. It works only when APP_ENV is local or testing
| (App\Services\Membership\PracticeGateway::isActive), whatever this setting says.
*/
return [
    'gateway' => env('MEMBERSHIP_GATEWAY'),
    'gateways' => [
        'paystack' => App\Services\Membership\PaystackGateway::class,
        'practice' => App\Services\Membership\PracticeGateway::class,
    ],
    // The live site works only with a live key (sk_live_), every other copy only with a test key (sk_test_). The webhook
    // secret is needed only if Paystack gives one for its newer, dated signature.
    'paystack' => [
        'secret_key' => env('PAYSTACK_SECRET_KEY'),
        'webhook_secret' => env('PAYSTACK_WEBHOOK_SECRET'),
    ],
    'max_gifts' => 10,
    'gift_valid_months' => 12,
];
