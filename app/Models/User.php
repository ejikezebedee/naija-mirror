<?php

namespace App\Models;

use App\Casts\KnownRole;
use App\Enums\Role;
use App\Support\Tables;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * @property Role $role
 * @property bool $notify_by_email
 * @property bool $is_system
 */
class User extends Authenticatable
{
    use Notifiable;

    protected $fillable = ['name', 'email', 'password', 'role', 'slug', 'job_title', 'bio', 'public_email', 'profile_links', 'is_active'];

    protected $hidden = ['password', 'remember_token', 'email', 'mfa_secret', 'mfa_recovery_codes', 'mfa_last_used_step', 'session_epoch'];

    protected $attributes = ['role' => 'reader', 'is_active' => true, 'session_epoch' => 0];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'role' => KnownRole::class,
            'notify_by_email' => 'boolean',
            'profile_links' => 'array',
            'is_active' => 'boolean',
            'is_system' => 'boolean',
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
        return $this->is_active && ($this->role->can($ability) || $this->isGranted($ability));
    }

    /** @return HasMany<StaffGrant, $this> */
    public function grants(): HasMany
    {
        return $this->hasMany(StaffGrant::class)->orderBy('id');
    }

    /** Whether a right on top of the role was given to this colleague and still runs. Never for people who are not staff. */
    private function isGranted(string $ability): bool
    {
        if (! isset(Role::GRANTABLE[$ability]) || ! $this->role->isStaff() || ! Tables::ready('staff_grants')) {
            return false;
        }
        if (! $this->relationLoaded('grants')) {
            $this->setRelation('grants', $this->grants()->current()->get());
        }

        return $this->grants->contains(fn (StaffGrant $grant) => $grant->ability === $ability && ($grant->until === null || $grant->until->isFuture()));
    }

    /**
     * The ability for one section: held everywhere (canAccess), or held on desks (Role::DESK_SCOPED) and the
     * section belongs to one of this person's desks (sub-sections of a desk's section count too).
     */
    public function canAccessFor(string $ability, ?int $categoryId): bool
    {
        if ($this->canAccess($ability)) {
            return true;
        }

        return $this->is_active && $categoryId !== null && $this->role->canOnDesk($ability)
            && in_array($categoryId, $this->deskCategoryIds(), true);
    }

    /** True when the person holds the ability everywhere or on at least one desk. */
    public function canAccessAnywhere(string $ability): bool
    {
        return $this->canAccess($ability) || ($this->is_active && $this->role->canOnDesk($ability) && $this->deskCategoryIds() !== []);
    }

    /** @var list<int>|null */
    private ?array $deskCategoryCache = null;

    /** @return list<int> sections (and their sub-sections) covered by this person's desks */
    public function deskCategoryIds(): array
    {
        if ($this->deskCategoryCache === null) {
            $ids = DB::table('desk_user')->join('category_desk', 'category_desk.desk_id', '=', 'desk_user.desk_id')
                ->where('desk_user.user_id', $this->id)->pluck('category_desk.category_id')->map(fn ($id) => (int) $id)->all();
            $children = $ids === [] ? [] : DB::table('categories')->whereIn('parent_id', $ids)->pluck('id')->map(fn ($id) => (int) $id)->all();
            $this->deskCategoryCache = array_values(array_unique([...$ids, ...$children]));
        }

        return $this->deskCategoryCache;
    }

    /** @return BelongsToMany<Desk, $this> */
    public function desks(): BelongsToMany
    {
        return $this->belongsToMany(Desk::class)->withPivot('is_lead');
    }

    /** Kept for backwards compatibility with the original foundation. */
    public function canEdit(): bool
    {
        return $this->canAccess('newsroom.access');
    }

    /** @return \Illuminate\Database\Eloquent\Relations\HasMany<Passkey, $this> */
    public function passkeys(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Passkey::class)->orderBy('id');
    }

    public function hasMfa(): bool
    {
        return $this->mfa_confirmed_at !== null && filled($this->mfa_secret);
    }

    /**
     * The account whose public profile this account's bylines use: itself, or the account it was merged into
     * (users.profile_user_id, App\Services\Newsroom\NewsroomByline). Bylines, structured data, the pages sitemap and
     * the author page all go through this, so one desk has one public address.
     */
    public function publicProfile(): User
    {
        $id = $this->getAttribute('profile_user_id');
        if ($id === null || (int) $id === (int) $this->id) {
            return $this;
        }

        return $this->profileUser ?? $this;
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<User, $this> */
    public function profileUser(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class, 'profile_user_id');
    }

    /**
     * True when the byline is a newsroom desk, not a person: the public profile is a system account (it can never
     * sign in, so no individual stands behind it). Structured data describes it as an Organization.
     */
    public function isCollectiveByline(): bool
    {
        return (bool) $this->publicProfile()->is_system;
    }

    /** @return list<int> this account and every account whose bylines use its public profile */
    public function bylineAccountIds(): array
    {
        // The release starts the new image before it migrates: until users.profile_user_id exists, each account is its own.
        if (! self::hasProfileColumn()) {
            return [(int) $this->id];
        }

        return User::query()->where('profile_user_id', $this->id)->pluck('id')->map(fn ($id) => (int) $id)
            ->prepend((int) $this->id)->unique()->values()->all();
    }

    private static ?bool $profileColumn = null;

    /** Whether users.profile_user_id exists (checked once per process; the migration resets it). */
    public static function hasProfileColumn(): bool
    {
        return self::$profileColumn ??= \Illuminate\Support\Facades\Schema::hasColumn('users', 'profile_user_id');
    }

    public static function forgetProfileColumn(): void
    {
        self::$profileColumn = null;
    }

    public function publicUrl(): string
    {
        return route('author', $this->publicProfile()->slug);
    }

    public function getRouteKeyName(): string
    {
        return 'id';
    }
}
