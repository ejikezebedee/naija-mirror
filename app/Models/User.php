<?php

namespace App\Models;

use App\Enums\Role;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Str;

/**
 * @property Role $role
 */
class User extends Authenticatable
{
    protected $fillable = ['name', 'email', 'password', 'role', 'slug', 'job_title', 'bio', 'public_email', 'profile_links', 'is_active'];

    protected $hidden = ['password', 'remember_token', 'email', 'mfa_secret', 'mfa_recovery_codes', 'mfa_last_used_step', 'session_epoch'];

    protected $attributes = ['role' => 'reader', 'is_active' => true, 'session_epoch' => 0];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'role' => Role::class,
            'profile_links' => 'array',
            'is_active' => 'boolean',
            'session_epoch' => 'integer',
            'mfa_secret' => 'encrypted',
            'mfa_recovery_codes' => 'encrypted:array',
            'mfa_confirmed_at' => 'datetime',
            'mfa_last_used_step' => 'integer',
            'last_login_at' => 'datetime',
            'password_changed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (User $user) {
            if (blank($user->slug)) {
                $user->slug = static::uniqueSlug($user->name);
            }
            if ($user->isDirty('password')) {
                $user->password_changed_at = now();
            }
        });
    }

    public static function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'staff';
        $slug = $base;
        for ($i = 2; static::where('slug', $slug)->exists(); $i++) {
            $slug = $base.'-'.$i;
        }

        return $slug;
    }

    public function articles(): HasMany
    {
        return $this->hasMany(Article::class);
    }

    public function canAccess(string $ability): bool
    {
        return $this->is_active && $this->role->can($ability);
    }

    /** Kept for backwards compatibility with the original foundation. */
    public function canEdit(): bool
    {
        return $this->canAccess('newsroom.access');
    }

    public function hasMfa(): bool
    {
        return $this->mfa_confirmed_at !== null && filled($this->mfa_secret);
    }

    public function publicUrl(): string
    {
        return route('author', $this->slug);
    }

    public function getRouteKeyName(): string
    {
        return 'id';
    }
}
