<?php

namespace App\Services\Shop\Rules;

/** All a rule can wait for. App\Services\Shop\Rules\Watch looks for it; nothing in the checkout or the payments knows about rules. */
enum RuleEvent: string
{
    case Paid = 'paid';

    case NotSent = 'not_sent';

    case Refunded = 'refunded';

    case ReturnAsked = 'return_asked';

    case MessageWaits = 'message_waits';

    case Low = 'low';

    case SoldOut = 'sold_out';

    case Margin = 'margin';

    case SupplierLate = 'supplier_late';

    case CompanyAsks = 'company_asks';

    case WorkLate = 'work_late';

    case Daily = 'daily';

    case Weekly = 'weekly';

    case Monthly = 'monthly';

    public function label(): string
    {
        return match ($this) {
            self::Paid => 'An order is paid',
            self::NotSent => 'A paid order is not sent after some days',
            self::Refunded => 'Money was given back',
            self::ReturnAsked => 'A buyer asks to send something back',
            self::MessageWaits => 'A buyer’s message waits for an answer',
            self::Low => 'Something falls to its “warn me” number',
            self::SoldOut => 'Something is sold out',
            self::Margin => 'A product earns too little',
            self::SupplierLate => 'A supplier order is late',
            self::CompanyAsks => 'A company asks for an account or a price',
            self::WorkLate => 'Regular work of the shop stands still',
            self::Daily => 'Every day: the figures of the day before',
            self::Weekly => 'Every Monday: the figures of the week before',
            self::Monthly => 'On the 1st: the figures of the month before',
        };
    }

    /** What else the owner chooses for it. @return list<string> */
    public function asks(): array
    {
        return match ($this) {
            self::Paid => ['currency', 'least', 'product', 'first'],
            self::NotSent => ['days'],
            self::MessageWaits => ['hours'],
            default => [],
        };
    }

    public function hasBuyer(): bool
    {
        return in_array($this, [self::Paid, self::NotSent, self::Refunded, self::ReturnAsked], true);
    }

    /** It lasts for a while and can come back: it is told once each time. */
    public function lasts(): bool
    {
        return in_array($this, [self::Low, self::SoldOut, self::Margin, self::SupplierLate, self::WorkLate], true);
    }

    /** Who sees the notice: those who may see such a thing anyway. */
    public function ability(): string
    {
        return match ($this) {
            self::Paid, self::NotSent => 'shop.orders',
            self::Refunded, self::Daily, self::Weekly, self::Monthly => 'shop.money',
            self::ReturnAsked, self::MessageWaits => 'shop.care',
            self::Low, self::SoldOut => 'shop.stock',
            self::Margin => 'shop.books',
            self::SupplierLate => 'shop.purchases',
            self::CompanyAsks, self::WorkLate => 'shop.settings',
        };
    }
}
