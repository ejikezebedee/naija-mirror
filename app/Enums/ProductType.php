<?php

namespace App\Enums;

/** What the shop sells. The stored values are part of the shop's addresses (/shop?type=...): do not rename them. */
enum ProductType: string
{
    case Digital = 'digital';
    case Clothing = 'clothing';
    case Music = 'music';

    public function label(): string
    {
        return match ($this) {
            self::Digital => 'Digital products',
            self::Clothing => 'T-shirts',
            self::Music => 'Songs',
        };
    }

    public function buyLabel(): string
    {
        return match ($this) {
            self::Digital => 'Get it',
            self::Clothing => 'Buy',
            self::Music => 'Buy the song',
        };
    }
}
