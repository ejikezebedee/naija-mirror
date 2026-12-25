<?php

namespace App\Services\Shop\Payments;

/** The payment companies the shop can use, and the ways to pay that are closed until the owner opens an account. */
final class Companies
{
    private const OPEN = ['paystack' => PaystackShop::class, 'practice' => PracticeShop::class];

    /** Shown in the office only. Nothing behind these is built or connected, and buyers never see them. */
    public const CLOSED = [
        'Bank transfer to your own account' => 'Needs your business bank details, and somebody who checks every day what arrived.',
        'Flutterwave' => 'Needs your Flutterwave account.',
        'Stripe (cards, Apple Pay, Google Pay, SEPA, Klarna)' => 'Needs your Stripe account. Ask Stripe first whether it accepts your business and country.',
        'PayPal' => 'Needs your PayPal business account.',
        'Pay by invoice' => 'Needs your business name, address and tax details, and your rules for who may pay later.',
        'Gift cards and store credit' => 'Needs your rules for how long they are good, and your tax adviser: it is money you hold for buyers.',
    ];

    /** The company that takes or took an order's money; null for a free order. */
    public static function of(string $key): ?PaymentCompany
    {
        $class = self::OPEN[$key] ?? null;

        return $class === null ? null : app($class);
    }
}
