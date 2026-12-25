<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A paper of a supplier, or a photo of a quality check. On the private disk; only a page that checks the right gives it.
 *
 * @property int|null $supplier_id
 * @property int|null $check_id
 * @property string $kind
 * @property string $name
 * @property string $path
 * @property string $type
 * @property int $size
 * @property string $sha256
 * @property \Illuminate\Support\Carbon|null $valid_until
 * @property \Illuminate\Support\Carbon $created_at
 */
class SupplierFile extends Model
{
    public const UPDATED_AT = null;

    public const KINDS = ['agreement' => 'Agreement', 'prices' => 'Price list', 'certificate' => 'Certificate', 'invoice' => 'Invoice', 'other' => 'Something else'];

    protected $fillable = ['supplier_id', 'check_id', 'kind', 'name', 'path', 'type', 'size', 'sha256', 'valid_until', 'user_id'];

    protected function casts(): array
    {
        return ['size' => 'integer', 'valid_until' => 'date'];
    }

    public function hasRunOut(): bool
    {
        return $this->valid_until !== null && $this->valid_until->toDateString() < now()->toDateString();
    }
}
