<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A previous value of a publisher setting, recorded by Setting::put() before each change. */
class SettingRevision extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['key', 'value', 'user_id', 'created_at'];

    protected function casts(): array
    {
        return ['value' => 'json', 'created_at' => 'datetime'];
    }

    /** The person whose change replaced this value. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
