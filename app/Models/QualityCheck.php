<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * Somebody looked at what was made. Never changed afterwards.
 *
 * @property int $job_id
 * @property int|null $user_id
 * @property int $good
 * @property int $bad
 * @property string|null $note
 * @property \Illuminate\Support\Carbon $created_at
 */
class QualityCheck extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['job_id', 'user_id', 'good', 'bad', 'note'];

    protected function casts(): array
    {
        return ['good' => 'integer', 'bad' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A quality check is not changed afterwards.'));
    }

    /** @return HasMany<SupplierFile, $this> */
    public function photos(): HasMany
    {
        return $this->hasMany(SupplierFile::class, 'check_id')->orderBy('id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
