<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An address a signed-in buyer chose to keep. Encrypted, with the same fields as an order's delivery address.
 *
 * @property int $id
 * @property string $email_hash
 * @property array<string, string> $address
 * @property bool $is_default
 */
class CustomerAddress extends Model
{
    public const MOST = 5;

    protected $fillable = ['email_hash', 'address', 'is_default'];

    protected $hidden = ['email_hash', 'address'];

    protected function casts(): array
    {
        return ['address' => 'encrypted:array', 'is_default' => 'boolean'];
    }

    /** @return list<string> */
    public function lines(): array
    {
        $a = $this->address;

        return array_values(array_filter([$a['name'], $a['street'], trim($a['postcode'].' '.$a['city']), $a['region'], (string) \Locale::getDisplayRegion('-'.$a['country'], 'en'), $a['phone']], fn (string $line) => $line !== ''));
    }
}
