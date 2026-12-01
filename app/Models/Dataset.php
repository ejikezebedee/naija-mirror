<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A dataset behind the newsroom's data journalism: a table uploaded as CSV, with its source, licence and how it
 * was compiled. Published datasets have a public page with a CSV download; their charts can be embedded in stories.
 *
 * @property int $id
 * @property string $title
 * @property string $slug
 * @property string|null $summary
 * @property string $source_name
 * @property string|null $source_url
 * @property string|null $licence
 * @property string|null $methodology
 * @property list<string> $columns
 * @property list<list<string>> $rows
 * @property int $row_count
 * @property bool $decimal_comma
 * @property string $status
 * @property Carbon|null $published_at
 * @property int|null $created_by
 * @property int|null $last_edited_by
 * @property int|null $published_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class Dataset extends Model
{
    protected $fillable = ['title', 'slug', 'summary', 'source_name', 'source_url', 'licence', 'methodology', 'columns', 'rows', 'row_count', 'decimal_comma', 'created_by'];

    protected function casts(): array
    {
        return ['columns' => 'array', 'rows' => 'array', 'row_count' => 'integer', 'decimal_comma' => 'boolean', 'published_at' => 'datetime'];
    }

    /** @return HasMany<DataChart, $this> */
    public function charts(): HasMany
    {
        return $this->hasMany(DataChart::class)->orderBy('id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isPublished(): bool
    {
        return $this->status === 'published';
    }

    /** A cell of this dataset as a number (see number()). */
    public function value(?string $cell): ?float
    {
        return self::number($cell, $this->decimal_comma);
    }

    /**
     * A cell as a finite number, or null when it is not one. Accepts thousands separators, spaces, currency signs
     * and a trailing percent sign; "(1,200)" is read as -1200, the accounting convention. With $decimalComma
     * (European spreadsheets) "1.234,5" is 1234.5; otherwise "1,234.5" is.
     */
    public static function number(?string $cell, bool $decimalComma = false): ?float
    {
        $text = trim((string) $cell);
        if ($text === '') {
            return null;
        }
        $negative = false;
        if (preg_match('/^\((.*)\)$/u', $text, $m)) {
            $negative = true;
            $text = $m[1];
        }
        $text = str_replace([' ', "\u{00A0}", "\u{202F}", "'", '₦', '$', '€', '£', '%'], '', $text);
        $text = $decimalComma ? str_replace(['.', ','], ['', '.'], $text) : str_replace(',', '', $text);
        if (! is_numeric($text)) {
            return null;
        }
        $value = (float) $text;
        if (! is_finite($value)) {
            return null;
        }

        return $negative ? -$value : $value;
    }
}
