<?php

namespace App\Services\Shop\Finance;

/** The accounts of the shop's books, with names for a person who is not an accountant. */
final class Accounts
{
    public const NAMES = [
        // What the shop has and what it owes.
        'paystack' => 'At the payment company', 'bank' => 'Your bank and cash', 'stock' => 'Goods on the shelf', 'payable' => 'To pay suppliers', 'commission_due' => 'To pay partners',
        'buyers_due' => 'To give back to buyers', 'tax' => 'Tax collected', 'own' => 'Put in or taken out by you',
        // What comes in, and what lowers it.
        'sales' => 'Products', 'delivery_income' => 'Delivery paid by buyers', 'wrap_income' => 'Gift wrapping', 'discounts' => 'Discounts', 'points' => 'Paid with points', 'refunds' => 'Refunds', 'tax_in_sales' => 'Tax inside the sales',
        // What it costs.
        'goods' => 'What the products cost', 'making' => 'Your own workshop', 'supplier_delivery' => 'Delivery from suppliers', 'delivery_cost' => 'Paid to carriers', 'fees' => 'Fees of the payment company', 'commission' => 'Commissions of partners',
        'packaging' => 'Packaging', 'returns' => 'Costs of returns', 'chargebacks' => 'Taken back by a buyer’s bank', 'advertising' => 'Advertising', 'other' => 'Other running costs', 'lost_stock' => 'Lost, damaged or used goods',
    ];

    /** Where the shop's money is. */
    public const MONEY = ['paystack', 'bank'];

    public const INCOME = ['sales', 'delivery_income', 'wrap_income'];

    /** Taken off the income to get net sales. */
    public const OFF = ['discounts', 'points', 'refunds', 'tax_in_sales'];

    public const GOODS = ['goods', 'making', 'supplier_delivery'];

    /** They come with each sale. */
    public const SELLING = ['delivery_cost', 'fees', 'commission', 'packaging', 'returns', 'chargebacks'];

    /** They come whether something is sold or not. */
    public const RUNNING = ['advertising', 'other', 'lost_stock'];
}
