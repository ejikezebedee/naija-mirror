<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Append-only, hash-chained audit record. Updates and deletes are refused at the
 * model layer; integrity can be checked with `php artisan audit:verify`.
 * Note: this detects tampering through the application; it is not protection
 * against a database administrator. Export offsite for independent retention.
 */
class AuditLog extends Model
{
    protected $fillable = ['user_id', 'event', 'subject', 'subject_type', 'subject_id', 'ip', 'context', 'prev_hash', 'hash'];

    protected function casts(): array
    {
        return ['context' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Audit records are append-only.'));
        static::deleting(fn () => throw new LogicException('Audit records are append-only.'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
