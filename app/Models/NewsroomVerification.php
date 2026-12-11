<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The independent verifier's result for one package (gate G6), bound to the content hash it read and to the token that
 * sent it (never the submitting token). Rows are never updated.
 *
 * @property int $id
 * @property int $newsroom_package_id
 * @property int $newsroom_token_id
 * @property string $verdict
 * @property string $content_hash
 * @property list<string> $unsupported_statements
 * @property string|null $neutrality_notes
 * @property bool $passed
 * @property Carbon|null $created_at
 */
class NewsroomVerification extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['newsroom_package_id', 'newsroom_token_id', 'verdict', 'content_hash', 'unsupported_statements', 'neutrality_notes', 'passed'];

    protected function casts(): array
    {
        return ['unsupported_statements' => 'array', 'passed' => 'boolean'];
    }

    /** @return BelongsTo<NewsroomPackage, $this> */
    public function package(): BelongsTo
    {
        return $this->belongsTo(NewsroomPackage::class, 'newsroom_package_id');
    }
}
