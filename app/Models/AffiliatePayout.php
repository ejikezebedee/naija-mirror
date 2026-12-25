<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A payment to a partner that the owner made himself, written down afterwards. The site never sends money.
 *
 * @property int $id
 * @property int $partner_id
 * @property string $currency
 * @property int $amount_minor
 * @property \Illuminate\Support\Carbon $paid_on
 * @property string|null $note
 */
class AffiliatePayout extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['partner_id', 'currency', 'amount_minor', 'paid_on', 'note', 'user_id'];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'paid_on' => 'date'];
    }
}
