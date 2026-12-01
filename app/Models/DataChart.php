<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A chart drawn from a dataset. Stories embed it with a paragraph containing only "[chart:ID]".
 *
 * @property int $id
 * @property int $dataset_id
 * @property string $title
 * @property string $type
 * @property int $label_column
 * @property list<int> $value_columns
 * @property string|null $unit
 * @property string|null $caption
 * @property int|null $created_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Dataset $dataset
 */
class DataChart extends Model
{
    /** Chart types and the most value columns each can show. */
    public const TYPES = ['bar' => ['label' => 'Bar chart (one value per row)', 'max' => 1], 'line' => ['label' => 'Line chart (up to four series)', 'max' => 4], 'table' => ['label' => 'Table (up to eight columns)', 'max' => 8]];

    protected $fillable = ['dataset_id', 'title', 'type', 'label_column', 'value_columns', 'unit', 'caption', 'created_by'];

    protected function casts(): array
    {
        return ['label_column' => 'integer', 'value_columns' => 'array'];
    }

    /** @return BelongsTo<Dataset, $this> */
    public function dataset(): BelongsTo
    {
        return $this->belongsTo(Dataset::class);
    }

    public function embedCode(): string
    {
        return '[chart:'.$this->id.']';
    }
}
