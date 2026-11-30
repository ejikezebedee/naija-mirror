<?php

namespace App\Enums;

enum FactCheckRating: string
{
    case True = 'true';
    case MostlyTrue = 'mostly-true';
    case Mixed = 'mixed';
    case Misleading = 'misleading';
    case MostlyFalse = 'mostly-false';
    case False = 'false';
    case Unproven = 'unproven';

    public function label(): string
    {
        return match ($this) {
            self::True => 'True',
            self::MostlyTrue => 'Mostly true',
            self::Mixed => 'Mixed',
            self::Misleading => 'Misleading',
            self::MostlyFalse => 'Mostly false',
            self::False => 'False',
            self::Unproven => 'Unproven',
        };
    }

    /** Position on a 1 (false) to 5 (true) scale for schema.org Rating; null when not on the scale. */
    public function scale(): ?int
    {
        return match ($this) {
            self::False => 1,
            self::MostlyFalse, self::Misleading => 2,
            self::Mixed => 3,
            self::MostlyTrue => 4,
            self::True => 5,
            self::Unproven => null,
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $rating) => $rating->value, self::cases());
    }
}
