<?php

namespace App\Services\Payments;

use RuntimeException;

/** A payment provider or ad network was asked to act while it is switched off (it always is, until the owner decides). */
final class ProviderNotActive extends RuntimeException
{
    public static function named(string $label): self
    {
        return new self($label.' is not switched on. Choosing, opening and activating a provider is the owner\'s decision.');
    }
}
