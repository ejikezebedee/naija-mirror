<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A picture a customer uploaded for their designs: checked, drawn anew and on the private disk.
 *
 * @property string $uuid
 * @property string $owner Studio::owner()
 * @property string $name
 * @property string $path
 * @property int $width
 * @property int $height
 * @property string $sha256
 * @property \Illuminate\Support\Carbon $rights_at when the customer said they may use it
 */
class DesignFile extends Model
{
    protected $fillable = ['uuid', 'owner', 'name', 'path', 'width', 'height', 'sha256', 'rights_at'];

    protected function casts(): array
    {
        return ['width' => 'integer', 'height' => 'integer', 'rights_at' => 'datetime'];
    }

    /** A smaller copy for the screen. */
    public function screenPath(): string
    {
        return dirname($this->path).'/screen.webp';
    }
}
