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

    /**
     * The duty roles (config newsroom_api.token_roles) whose duty scopes a scope list touches. stories:read is shared by
     * every role and is not a duty.
     *
     * @param  list<string>  $scopes
     * @return list<string>
     */
    public static function dutiesOf(array $scopes): array
    {
        $duties = [];
        foreach ((array) config('newsroom_api.token_roles') as $role => $roleScopes) {
            $dutyScopes = array_diff((array) $roleScopes, ['stories:read']);
            if (array_intersect($scopes, $dutyScopes) !== []) {
                $duties[] = (string) $role;
            }
        }

        return $duties;
    }

    /**
     * Why a scope list breaks the separation of duties (submitting, verifying and publishing must be held by three
     * different tokens), or null when it does not.
     *
     * @param  list<string>  $scopes
     */
    public static function scopeConflict(array $scopes): ?string
    {
        $duties = self::dutiesOf($scopes);

        return count($duties) > 1 ? 'the scopes combine the duties of '.implode(' and ', $duties).', which must be held by separate tokens' : null;
    }

    /** The token's role: research, verify or publish; "read-only" for stories:read alone; "mixed" for a forbidden combination. */
    public function role(): string
    {
        $duties = self::dutiesOf($this->scopes ?? []);

        return match (count($duties)) {
            0 => 'read-only',
            1 => $duties[0],
            default => 'mixed',
        };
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
        // A token made before the separation of duties was enforced (or edited in the database) is never usable.
        if (($conflict = self::scopeConflict($this->scopes ?? [])) !== null) {
            return $conflict;
        }

        return null;
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
