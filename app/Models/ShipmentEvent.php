<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One thing that happened to a parcel. Holds nothing about the buyer.
 *
 * @property int $shipment_id
 * @property string $status
 * @property string|null $reason Shipment::REASONS
 * @property int|null $user_id
 * @property \Illuminate\Support\Carbon $created_at
 */
class ShipmentEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['status', 'reason', 'user_id', 'created_at'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('The history of a parcel is append-only.'));
    }
}
