<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * A dated development on a project, promise or budget line, with its source.
 *
 * @property int $id
 * @property string $subject_type
 * @property int $subject_id
 * @property Carbon $happened_on
 * @property string $title
 * @property string|null $note
 * @property string|null $source_url
 * @property int|null $created_by
 */
class AccountabilityUpdate extends Model
{
    protected $fillable = ['happened_on', 'title', 'note', 'source_url', 'created_by'];

    protected function casts(): array
    {
        return ['happened_on' => 'date'];
    }

    /** @return MorphTo<Model, $this> */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
