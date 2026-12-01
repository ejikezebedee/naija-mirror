<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A passkey (WebAuthn credential) a staff member registered. `record` is the verified credential record as JSON
 * (public key, signature counter, backup flags); `credential_hash` is the SHA-256 of the raw credential id, for lookup.
 *
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property string $credential_hash
 * @property string $credential_id
 * @property string $record
 * @property Carbon|null $last_used_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read User $user
 */
class Passkey extends Model
{
    protected $fillable = ['user_id', 'name', 'credential_hash', 'credential_id', 'record'];

    protected $hidden = ['record', 'credential_id', 'credential_hash'];

    protected function casts(): array
    {
        return ['last_used_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
