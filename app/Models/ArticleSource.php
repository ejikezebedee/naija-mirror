<?php

namespace App\Models;

use App\Services\Newsroom\DeskSections;
use App\Services\Newsroom\PublicCopy;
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

    protected $fillable = ['article_id', 'title', 'url', 'public_url', 'publisher', 'outlet', 'source_type', 'accessed_on', 'published_on', 'on_movement_site', 'verified_by', 'verified_at', 'verification_note', 'position'];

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
     * (review round 1, finding 1) a source on the same website as another source of the story that is run by a movement
     * by the one rule movementDomainsIn() applies (marked as on a movement's site, on a known movement website, or not a
     * statement and published under a watched movement's name), the rule the public copy checks use too. Only true counts
     * (round 2, finding 11): a statement a person added without that mark, or a record from before the column, is a
     * reprint until shown otherwise, so an independent outlet's other pages stay linked. Its address stays on the server
     * for audit and verification.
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
        foreach (self::movementDomainsIn($siblings) as $domain) {
            if (RegistrableDomain::hostMatches(strtolower($host), $domain)) {
                return true;
            }
        }

        return false;
    }

    /**
     * What readers are told about a source they see unlinked, so that they can find it themselves (owner, 2026-12-13): who
     * published it and where, in plain words. A movement's statement keeps its attribution ("Statement by IPOB") and
     * says whether it sits on the movement's own website or was carried by another outlet; another source on a website
     * run by a movement names its publisher and type. The address is never part of it (MV-10: never its address).
     *
     * @param  iterable<ArticleSource>  $siblings  the story's sources (isShownUnlinked())
     */
    public function unlinkedOrigin(iterable $siblings = []): string
    {
        if ($this->isMovementStatement()) {
            $who = 'Statement by '.($this->publisher ?: 'a movement');
            if ($this->on_movement_site === true || $this->onMovementHost()) {
                return $who.' on its own website';
            }

            return filled($this->outlet) && mb_strtolower(trim((string) $this->outlet)) !== mb_strtolower(trim((string) $this->publisher))
                ? $who.', as carried by '.$this->outlet
                : $who;
        }

        return ($this->publisher ? $this->publisher.' ' : '').'('.(self::TYPES[$this->source_type] ?? 'Source').'), on a website run by a movement';
    }

    /** Whether the source's own address is on a known movement website (config autonomist_movements.movement_domains). */
    private function onMovementHost(): bool
    {
        $host = $this->url ? parse_url((string) $this->url, PHP_URL_HOST) : null;

        return is_string($host) && DeskSections::isMovementHost($host);
    }

    /**
     * The checked public copy readers may follow instead (an official, court, UN or independent outlet's page carrying the
     * same words; Services\Newsroom\PublicCopy), or null. Shown only beside a source readers see unlinked. Checked again
     * whenever it is shown, with the same movement-site rule as isShownUnlinked() (movementDomainsIn()), so a website
     * added to the movement list later, or a copy stored some other way, is never linked.
     *
     * @param  iterable<ArticleSource>  $siblings  the story's sources
     */
    public function publicCopyUrl(iterable $siblings = []): ?string
    {
        if (blank($this->public_url)) {
            return null;
        }

        return PublicCopy::problem((string) $this->public_url, $this->url, self::movementDomainsIn([$this, ...$siblings])) === null
            ? (string) $this->public_url : null;
    }

    /** The website of an address as readers see it ("vanguardngr.com"), for the public copy's link text. */
    public static function shownHost(string $url): string
    {
        return (string) preg_replace('/^www\./i', '', strtolower((string) parse_url($url, PHP_URL_HOST)));
    }

    /**
     * The registrable domains of a story's sources that are run by a movement, by the rule isShownUnlinked() uses: a
     * source marked as on a movement's site, on a known movement website, or (not a statement, whose publisher is the
     * movement by design, even when an independent outlet carried it) whose publisher names a watched movement. The known
     * list itself (config autonomist_movements.movement_domains) is added by PublicCopy::problem.
     *
     * @param  iterable<ArticleSource>  $sources
     * @return list<string>
     */
    public static function movementDomainsIn(iterable $sources): array
    {
        $domains = [];
        foreach ($sources as $source) {
            $runByMovement = $source->on_movement_site === true || $source->onMovementHost()
                || (! $source->isMovementStatement() && DeskSections::watchedIn((string) $source->publisher) !== []);
            if ($runByMovement && $source->url && ($domain = RegistrableDomain::ofUrl((string) $source->url)) !== null) {
                $domains[] = strtolower($domain);
            }
        }

        return array_values(array_unique($domains));
    }

    public function isVerified(): bool
    {
        return $this->verified_at !== null;
    }

    /** Source types that are the original statement, record or interview, not a report about it. */
    public const PRIMARY_TYPES = ['official', 'document', 'data', 'interview', 'movement_statement'];

    public function isPrimary(): bool
    {
        return in_array($this->source_type, self::PRIMARY_TYPES, true);
    }

    /**
     * What makes two reference entries the same entry (audit brief 2026-12-13, P0 item 2): the same address, title,
     * publisher and type, word for word after trimming spaces. Only the address's scheme and host are compared without
     * regard to case (they are case-insensitive on the web); the path, query and "#fragment" must match exactly, so two
     * pages of one PDF ("#page=3", "#page=7") or two differently titled entries stay distinct evidence and are all kept.
     */
    public static function entryKey(?string $url, ?string $title, ?string $publisher, ?string $type): string
    {
        return implode('|', [self::normalisedUrl($url), trim((string) $title), trim((string) $publisher), (string) $type]);
    }

    public static function normalisedUrl(?string $url): string
    {
        $url = trim((string) $url);
        if (! preg_match('#^([a-z][a-z0-9+.-]*://)([^/?\#]*)(.*)$#i', $url, $m)) {
            return $url;
        }

        return strtolower($m[1].$m[2]).$m[3];
    }

    /**
     * The story's reference entries as readers see them: an entry repeated word for word (entryKey) is listed once, in
     * the place it first appears; when one of the repeats was checked by our desk, that one is shown. Nothing is deleted:
     * the records, their revisions and the automated checks stay as stored.
     *
     * @param  iterable<ArticleSource>  $sources
     * @return \Illuminate\Support\Collection<int, ArticleSource>
     */
    public static function distinctForReaders(iterable $sources): \Illuminate\Support\Collection
    {
        $kept = [];
        foreach ($sources as $source) {
            $key = self::entryKey($source->url, $source->title, $source->publisher, $source->source_type);
            if (! isset($kept[$key]) || (! $kept[$key]->isVerified() && $source->isVerified())) {
                $kept[$key] = $source; // replacing a key keeps its first place in the list
            }
        }

        return collect(array_values($kept));
    }
}
