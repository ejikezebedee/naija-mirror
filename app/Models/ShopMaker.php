<?php

namespace App\Models;

use App\Services\Shop\Legal\Markets;
use Illuminate\Database\Eloquent\Model;

/**
 * A company that makes products, or answers for their safety in the European Union. Buyers read all of it beside the product.
 *
 * @property string $name
 * @property string $address
 * @property string $country
 * @property string $contact an email address or a web page
 */
class ShopMaker extends Model
{
    protected $fillable = ['name', 'address', 'country', 'contact'];

    public function isInEu(): bool
    {
        return in_array($this->country, Markets::EU, true);
    }

    public function countryName(): string
    {
        return (string) \Locale::getDisplayRegion('-'.$this->country, 'en');
    }
}
