<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * What a signed-in buyer has in the cart and saved for later, so it is there on every device (App\Support\Cart).
 *
 * @property string $email_hash
 * @property array<string, array{product: int, option: ?string, quantity: int, artwork?: string}> $lines
 * @property array<string, array{product: int, option: ?string}> $saved
 */
class CustomerBasket extends Model
{
    /** Days after the last change; the privacy page says it. */
    public const KEPT = 180;

    protected $fillable = ['email_hash', 'lines', 'saved'];

    protected $hidden = ['email_hash'];

    protected function casts(): array
    {
        return ['lines' => 'array', 'saved' => 'array'];
    }
}
