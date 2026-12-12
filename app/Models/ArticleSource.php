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
     * Whether readers must see this source as plain text, never as a link: a movement's own statement; a source marked
     * as on a movement's site (on_movement_site) or whose publisher names a watched movement (round 2, finding 1); a
     * source on a website run by a movement (config autonomist_movements.movement_domains), however it was added; or
     * (review round 1, finding 1) a source on the same website as another source of the story marked as on a movement's
     * site. Only true counts (round 2, finding 11): a statement a person added without that mark, or a record from
     * before the column, is a reprint until shown otherwise, so an independent outlet's other pages stay linked. Its
     * address stays on the server for audit and verification.
     *
     * @param  iterable<ArticleSource>  $siblings  the story's sources
     */
    public function isShownUnlinked(iterable $siblings = []): bool
    {
        if ($this->isMovementStatement() || $this->on_movement_site === true || DeskSections::watchedIn((string) $this->publisher) !== []) {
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
            if ($sibling->on_movement_site === true && $sibling->url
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
