<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Small key/value store for editorial configuration (publisher profile, contacts,
 * policy pages, feature switches). Cached; the cache is cleared on every write.
 * Every change keeps the previous value in setting_revisions.
 */
class Setting extends Model
{
    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['key', 'value', 'updated_by'];

    protected function casts(): array
    {
        return ['value' => 'json'];
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        // Asked hundreds of times for one page, so it is kept for this request or job. A worker's next job starts without it.
        $all = Cache::memo()->rememberForever('settings:all', fn () => static::query()->get()->mapWithKeys(
            fn (self $setting) => [$setting->key => $setting->value]
        )->all());

        return array_key_exists($key, $all) && $all[$key] !== null && $all[$key] !== '' ? $all[$key] : $default;
    }

    /**
     * The stored value read from the database, never from the cache. For values a safety decision acts on (the
     * automated newsroom's switch, pause and limits): get() refills the shared cache from a read that can race a put()
     * (read before the commit, written after the forget), which would leave a stale value there until the next put().
     */
    public static function uncached(string $key, mixed $default = null): mixed
    {
        $value = static::query()->find($key)?->value;

        return $value !== null && $value !== '' ? $value : $default;
    }

    public static function put(string $key, mixed $value, ?int $userId = null): void
    {
        DB::transaction(function () use ($key, $value, $userId) {
            $existing = static::query()->lockForUpdate()->find($key);
            if ($existing !== null && $existing->value !== $value) {
                SettingRevision::query()->create([
                    'key' => $key,
                    'value' => $existing->value,
                    'user_id' => $userId,
                    'created_at' => now(),
                ]);
            }
            static::query()->updateOrCreate(['key' => $key], ['value' => $value, 'updated_by' => $userId]);
        });
        self::forgetKept();
        // Settings shape public pages (publisher text, front-page choices, feature switches): a new generation of the
        // public caches, the server-side page cache included, so the change shows at once.
        app(\App\Services\ContentCache::class)->bump();
    }

    /** Whoever changes the table without put() calls this: the cache and what this request keeps are read anew. */
    public static function forgetKept(): void
    {
        Cache::memo()->forget('settings:all');
    }

    /** When a setting last changed and who changed it (null editor = installed default). */
    public static function lastChange(string $key): ?self
    {
        return static::query()->with('editor:id,name')->find($key);
    }

    /** @return BelongsTo<User, $this> */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
