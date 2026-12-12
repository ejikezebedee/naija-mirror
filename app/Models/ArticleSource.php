<?php

namespace App\Models;

use App\Services\Newsroom\DeskSections;
use App\Services\Newsroom\RegistrableDomain;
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

    protected $fillable = ['article_id', 'title', 'url', 'publisher', 'source_type', 'accessed_on', 'published_on', 'on_movement_site', 'verified_by', 'verified_at', 'verification_note', 'position'];

    protected function casts(): array
    {
        return ['accessed_on' => 'date', 'published_on' => 'date', 'on_movement_site' => 'boolean', 'verified_at' => 'datetime'];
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
     * Whether this source is a movement's own statement (owner decision of 2026-12-12): shown to readers as "Statement
     * by <movement> (not linked)", never linked, never its address.
     */
    public function isMovementStatement(): bool
    {
        return $this->source_type === 'movement_statement';
    }

    /**
     * Whether readers must see this source as plain text, never as a link: a movement's own statement, a source on a
     * website run by a movement (config autonomist_movements.movement_domains), however it was added, or (review round
     * 1, finding 1) a source on the same website as a statement of the same story that sits on the movement's own site
     * (on_movement_site; unknown counts as yes). A statement republished by an independent outlet does not affect that
     * outlet's other pages. Its address stays on the server for audit and verification.
     *
     * @param  iterable<ArticleSource>  $siblings  the story's sources
     */
    public function isShownUnlinked(iterable $siblings = []): bool
    {
        if ($this->isMovementStatement()) {
            return true;
        }
        $host = $this->url ? parse_url((string) $this->url, PHP_URL_HOST) : null;
        if (! is_string($host)) {
            return false;
        }
        if (DeskSections::isMovementHost($host)) {
            return true;
        }
        foreach ($siblings as $sibling) {
            if ($sibling->isMovementStatement() && $sibling->on_movement_site !== false && $sibling->url
                && ($domain = RegistrableDomain::ofUrl((string) $sibling->url)) !== null && RegistrableDomain::hostMatches(strtolower($host), $domain)) {
                return true;
            }
        }

        return false;
    }

    public function isVerified(): bool
    {
        return $this->verified_at !== null;
    }
}
