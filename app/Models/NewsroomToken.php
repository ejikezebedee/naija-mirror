<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A scoped bearer token for the automated newsroom API. Only the sha256 hash of the secret is stored; the secret is
 * shown once, by `php artisan newsroom:token create`.
 *
 * @property int $id
 * @property string $name
 * @property string $token_hash
 * @property list<string> $scopes
 * @property Carbon|null $expires_at
 * @property Carbon|null $last_used_at
 * @property string|null $last_used_ip
 * @property Carbon|null $revoked_at
 * @property int|null $created_by
 */
class NewsroomToken extends Model
{
    public const PREFIX = 'nmr_';

    protected $fillable = ['name', 'token_hash', 'scopes', 'expires_at', 'created_by'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'expires_at' => 'datetime',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * Create a token and return it with its secret (the only time the secret exists outside the caller's hands).
     *
     * @param  list<string>  $scopes
     * @return array{0: self, 1: string}
     */
    public static function issue(string $name, array $scopes, ?int $days, ?int $createdBy = null): array
    {
        $secret = self::PREFIX.Str::random(48);
        $token = self::query()->create([
            'name' => $name,
            'token_hash' => self::hash($secret),
            'scopes' => array_values(array_unique($scopes)),
            'expires_at' => $days !== null && $days > 0 ? now()->addDays($days) : null,
            'created_by' => $createdBy,
        ]);

        return [$token, $secret];
    }

    public static function hash(string $secret): string
    {
        return hash('sha256', $secret);
    }

    /**
     * The token whose secret this is, active or not. The lookup is by the sha256 of the presented secret (an index
     * lookup that reveals nothing about stored secrets), confirmed with a constant-time comparison.
     */
    public static function findBySecret(string $secret): ?self
    {
        if (! str_starts_with($secret, self::PREFIX) || strlen($secret) > 200) {
            return null;
        }
        $hash = self::hash($secret);
        $token = self::query()->where('token_hash', $hash)->first();

        return $token !== null && hash_equals($token->token_hash, $hash) ? $token : null;
    }

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopes ?? [], true);
    }

    /** Null when the token may be used now; otherwise why not. */
    public function refusal(): ?string
    {
        if ($this->revoked_at !== null) {
            return 'token revoked';
        }
        if ($this->expires_at !== null && $this->expires_at->isPast()) {
            return 'token expired';
        }

        return null;
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
