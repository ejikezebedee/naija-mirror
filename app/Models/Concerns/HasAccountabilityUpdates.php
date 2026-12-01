<?php

namespace App\Models\Concerns;

use App\Models\AccountabilityUpdate;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/** Dated updates (site visits, fund releases, statements) on an accountability record. */
trait HasAccountabilityUpdates
{
    public static function bootHasAccountabilityUpdates(): void
    {
        static::deleting(fn ($record) => $record->updates()->delete());
    }

    /** @return MorphMany<AccountabilityUpdate, $this> */
    public function updates(): MorphMany
    {
        return $this->morphMany(AccountabilityUpdate::class, 'subject')->orderByDesc('happened_on')->orderByDesc('id');
    }
}
