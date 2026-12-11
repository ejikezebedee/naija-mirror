<?php

namespace App\Models;

use App\Services\Newsroom\DeskSections;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ArticleSource extends Model
{
    public const TYPES = [
        'official' => 'Official record',
        'document' => 'Document',
        'data' => 'Dataset',
        'interview' => 'Interview',
        'media' => 'Media report',
        'other' => 'Other',
        // Owner decision of 2026-12-12: a movement's own publication, shown to readers as plain text, never linked.
        'movement_statement' => 'Statement by a movement',
    ];

    protected $fillable = ['article_id', 'title', 'url', 'publisher', 'source_type', 'accessed_on', 'published_on', 'verified_by', 'verified_at', 'verification_note', 'position'];

    protected function casts(): array
    {
        return ['accessed_on' => 'date', 'published_on' => 'date', 'verified_at' => 'datetime'];
    }

    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class);
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    /**
     * Whether readers must see this source as plain text, never as a link: a movement's own statement (owner decision of
     * 2026-12-12), or any source on a website run by a movement (config autonomist_movements.movement_domains), however
     * it was added. Its address stays on the server for audit and verification.
     */
    public function isMovementStatement(): bool
    {
        if ($this->source_type === 'movement_statement') {
            return true;
        }
        $host = $this->url ? parse_url((string) $this->url, PHP_URL_HOST) : null;

        return is_string($host) && DeskSections::isMovementHost($host);
    }

    public function isVerified(): bool
    {
        return $this->verified_at !== null;
    }
}
