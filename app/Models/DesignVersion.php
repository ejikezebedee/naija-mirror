<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * How a design was before a change.
 *
 * @property int $revision
 * @property array{sides: array<string, list<array<string, mixed>>>} $content
 * @property \Illuminate\Support\Carbon $created_at
 */
class DesignVersion extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['revision', 'content'];

    protected function casts(): array
    {
        return ['revision' => 'integer', 'content' => 'array'];
    }
}
