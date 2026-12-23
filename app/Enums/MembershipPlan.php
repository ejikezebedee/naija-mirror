<?php

namespace App\Enums;

use Carbon\CarbonInterface;

enum MembershipPlan: string
{
    case Month = 'month';
    case Year = 'year';

    public function label(): string
    {
        return $this === self::Month ? 'One month' : 'One year';
    }

    public function per(): string
    {
        return $this === self::Month ? 'a month' : 'a year';
    }

    public function extend(CarbonInterface $from): CarbonInterface
    {
        return $this === self::Month ? $from->copy()->addMonthNoOverflow() : $from->copy()->addYearNoOverflow();
    }
}
