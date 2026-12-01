<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One piece of evidence. Files are stored encrypted (App\Services\Investigations\EvidenceVault); a confidential
 * source reference is encrypted in the database and hidden on screen until a team member reveals it (audited).
 *
 * @property int $id
 * @property int $investigation_id
 * @property string $kind
 * @property string $title
 * @property string|null $description
 * @property string|null $source_ref
 * @property string|null $reference_url
 * @property string|null $file_path
 * @property string|null $file_name
 * @property string|null $mime
 * @property int|null $size
 * @property string|null $sha256
 * @property int|null $added_by
 * @property Carbon $created_at
 * @property-read Investigation $investigation
 * @property-read User|null $adder
 */
class InvestigationEvidence extends Model
{
    protected $table = 'investigation_evidence';

    public const KINDS = [
        'document' => 'Document', 'interview' => 'Interview note', 'data' => 'Data', 'photo' => 'Photo', 'recording' => 'Recording',
        'source' => 'Source contact', 'public_record' => 'Public record', 'other' => 'Other',
    ];

    protected $fillable = ['investigation_id', 'kind', 'title', 'description', 'source_ref', 'reference_url', 'added_by'];

    protected $hidden = ['source_ref', 'file_path'];

    protected function casts(): array
    {
        return ['source_ref' => 'encrypted', 'size' => 'integer'];
    }

    /** @return BelongsTo<Investigation, $this> */
    public function investigation(): BelongsTo
    {
        return $this->belongsTo(Investigation::class);
    }

    /** @return BelongsTo<User, $this> */
    public function adder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'added_by');
    }
}
