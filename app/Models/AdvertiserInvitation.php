<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A single-use, expiring invitation for one person at an advertiser to open an advertiser-portal account.
 * Only the SHA-256 of the token is stored; the link is shown once to the staff member who created it.
 *
 * @property int $id
 * @property int $advertiser_id
 * @property string $email
 * @property int|null $invited_by
 * @property Carbon $expires_at
 * @property Carbon|null $accepted_at
 * @property Carbon|null $revoked_at
 * @property Carbon $created_at
 * @property-read Advertiser $advertiser
 */
class AdvertiserInvitation extends Model
{
    public const VALID_DAYS = 7;

    protected $fillable = ['advertiser_id', 'email', 'token_hash', 'invited_by', 'expires_at'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'accepted_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    /** @return BelongsTo<Advertiser, $this> */
    public function advertiser(): BelongsTo
    {
        return $this->belongsTo(Advertiser::class);
    }

    public function isUsable(): bool
    {
        return $this->accepted_at === null && $this->revoked_at === null && $this->expires_at->isFuture();
    }

    /** @return array{0: self, 1: string} the invitation and its plain token (never stored) */
    public static function issue(Advertiser $advertiser, string $email, User $by): array
    {
        $token = Str::random(64);
        $invitation = self::create([
            'advertiser_id' => $advertiser->id,
            'email' => mb_strtolower(trim($email)),
            'token_hash' => hash('sha256', $token),
            'invited_by' => $by->id,
            'expires_at' => now()->addDays(self::VALID_DAYS),
        ]);

        return [$invitation, $token];
    }

    public static function findByToken(string $token): ?self
    {
        return self::query()->where('token_hash', hash('sha256', $token))->first();
    }
}
