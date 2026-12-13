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
     * Whole-host platforms (review of 7639314): many unrelated people publish under one host (facebook.com/ipob,
     * youtube.com/@biafra), so a mark "on a movement's own website" on one of their pages never makes any website the
     * movement's (movementSiteOf()). A host on the known movement list still counts.
     */
    public const WHOLE_HOST_PLATFORMS = [
        'facebook.com', 'fb.com', 'instagram.com', 'x.com', 'twitter.com', 'youtube.com', 'youtu.be', 'tiktok.com', 't.me', 'telegram.org',
        'telegram.me', 'whatsapp.com', 'linkedin.com', 'threads.net', 'soundcloud.com', 'spotify.com', 'reddit.com', 'medium.com',
        'blogger.com', 'sites.google.com', 'google.com', 'scribd.com', 'issuu.com', 'archive.org',
    ];

    /**
     * Per-subdomain hosting platforms (review of 7639314): each site has its own host (biafranews.substack.com,
     * biafravoice.netlify.app), so a mark makes that full host the movement's website, never the whole platform.
     */
    public const SUBDOMAIN_PLATFORMS = [
        'substack.com', 'blogspot.com', 'wordpress.com', 'tumblr.com', 'wixsite.com', 'weebly.com', 'github.io', 'gitlab.io',
        'pages.dev', 'workers.dev', 'netlify.app', 'vercel.app', 'web.app', 'firebaseapp.com', 'herokuapp.com', 'onrender.com',
        'carrd.co', 'webflow.io', 'squarespace.com', 'wixstudio.io', 'ghost.io', 'mystrikingly.com', 'jimdosite.com', 'site123.me',
    ];

    /**
     * Whether readers must see this source as plain text, never as a link: a movement's own statement; a source marked
     * as on a movement's site (on_movement_site) or whose publisher names a watched movement (round 2, finding 1); a
     * source on a website run by a movement (config autonomist_movements.movement_domains), however it was added; or
     * (review round 1, finding 1) a source on a website another source of the story is marked as being on
     * (movementDomainsIn(), the one rule the public copy checks use too). Only true counts (round 2, finding 11): a
     * statement a person added without that mark, or a record from before the column, is a reprint until shown otherwise,
     * so an independent outlet's other pages stay linked. Its address stays on the server for audit and verification.
     *
     * @param  iterable<ArticleSource>  $siblings  the story's sources
     * @param  list<string>|null  $movementDomains  movementDomainsIn($siblings), when the caller has it (one computation per page)
     */
    public function isShownUnlinked(iterable $siblings = [], ?array $movementDomains = null): bool
    {
        if ($this->isMovementStatement() || $this->on_movement_site === true || DeskSections::watchedIn((string) $this->publisher) !== []) {
            return true;
        }

        return $this->onMovementWebsite($movementDomains ?? self::movementDomainsIn($siblings));
    }

    /** Whether the source's address is on a known movement website or on one of $movementDomains (movementDomainsIn()). */
    private function onMovementWebsite(array $movementDomains): bool
    {
        $host = $this->url ? parse_url((string) $this->url, PHP_URL_HOST) : null;
        if (! is_string($host)) {
            return false;
        }
        if (DeskSections::isMovementHost($host)) {
            return true;
        }
        foreach ($movementDomains as $domain) {
            if (RegistrableDomain::hostMatches(strtolower($host), $domain)) {
                return true;
            }
        }

        return false;
    }

    /**
     * What readers are told about a source they see unlinked, so that they can find it themselves (owner, 2026-12-13): who
     * published it and where, in plain words. A movement's statement keeps its attribution ("Statement by IPOB") and
     * says whether it sits on the movement's own website or was carried by another outlet. Another source names its
     * publisher and type, and says "on a website run by a movement" only when the website is one (known list, or marked
     * by one of the story's sources), never because of a name alone (an interview of a movement's leader on the BBC is
     * not on a movement's website). The address is never part of it (MV-10: never its address).
     *
     * @param  iterable<ArticleSource>  $siblings  the story's sources (isShownUnlinked())
     * @param  list<string>|null  $movementDomains  movementDomainsIn($siblings), when the caller has it
     */
    public function unlinkedOrigin(iterable $siblings = [], ?array $movementDomains = null): string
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
        $what = ($this->publisher ? $this->publisher.' ' : '').'('.(self::TYPES[$this->source_type] ?? 'Source').')';
        $movementSite = $this->onMovementWebsite($movementDomains ?? self::movementDomainsIn($siblings))
            || ($this->on_movement_site === true && self::movementSiteOf((string) $this->url) !== null);

        return $movementSite ? $what.', on a website run by a movement' : $what;
    }

    /** Whether the source's own address is on a known movement website (config autonomist_movements.movement_domains). */
    private function onMovementHost(): bool
    {
        $host = $this->url ? parse_url((string) $this->url, PHP_URL_HOST) : null;

        return is_string($host) && DeskSections::isMovementHost($host);
    }

    /**
     * The website a mark "on a movement's own website" makes the movement's, for a source at $url: its registrable domain
     * (biafra-voice.net); on a per-subdomain hosting platform (SUBDOMAIN_PLATFORMS) its full host without "www."
     * (biafranews.substack.com), never the platform; null on a whole-host platform (WHOLE_HOST_PLATFORMS) or on a
     * platform's own host (substack.com itself), where many unrelated people publish.
     */
    public static function movementSiteOf(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return null;
        }
        $host = (string) preg_replace('/^www\./', '', rtrim(strtolower($host), '.'));
        foreach (self::WHOLE_HOST_PLATFORMS as $platform) {
            if (RegistrableDomain::hostMatches($host, $platform)) {
                return null;
            }
        }
        foreach (self::SUBDOMAIN_PLATFORMS as $platform) {
            if (RegistrableDomain::hostMatches($host, $platform)) {
                return $host === $platform ? null : $host;
            }
        }

        return RegistrableDomain::of($host);
    }

    /**
     * The checked public copy readers may follow instead (an official, court, UN or independent outlet's page carrying the
     * same words; Services\Newsroom\PublicCopy), or null. Shown only beside a source readers see unlinked. Checked again
     * whenever it is shown, with the same movement-site rule as isShownUnlinked() (movementDomainsIn()), so a website
     * added to the movement list later, or a copy stored some other way, is never linked.
     *
     * @param  iterable<ArticleSource>  $siblings  the story's sources
     * @param  list<string>|null  $movementDomains  movementDomainsIn() of the story's sources, when the caller has it
     */
    public function publicCopyUrl(iterable $siblings = [], ?array $movementDomains = null): ?string
    {
        if (blank($this->public_url)) {
            return null;
        }
        $domains = array_values(array_unique([...($movementDomains ?? self::movementDomainsIn($siblings)), ...self::movementDomainsIn([$this])]));

        return PublicCopy::problem((string) $this->public_url, $this->url, $domains) === null ? (string) $this->public_url : null;
    }

    /** The website of an address as readers see it ("vanguardngr.com"), for the public copy's link text. */
    public static function shownHost(string $url): string
    {
        return (string) preg_replace('/^www\./i', '', strtolower((string) parse_url($url, PHP_URL_HOST)));
    }

    /**
     * The registrable domains of a story's sources that are run by a movement: those of sources marked as on a movement's
     * site (on_movement_site: the newsroom sets it when the outlet, the website's own name, is or names the movement, and
     * for a statement on a known movement website) or on a known movement website. A name typed by a person (the editor's
     * "Publisher or originator", which may be the person interviewed) never makes a domain the movement's. A mark on a
     * per-subdomain hosting platform gives the full host, and a mark on a whole-host platform gives nothing
     * (movementSiteOf()). The admin form marks a source as the newsroom does (ArticleExtrasController::movementSiteMark).
     * The one rule for isShownUnlinked(), the editor's public copy check
     * and publicCopyUrl(). The known list itself (config autonomist_movements.movement_domains) is added by
     * PublicCopy::problem and isShownUnlinked().
     *
     * @param  iterable<ArticleSource>  $sources
     * @return list<string>
     */
    public static function movementDomainsIn(iterable $sources): array
    {
        $domains = [];
        foreach ($sources as $source) {
            if (! $source->url) {
                continue;
            }
            $domain = $source->onMovementHost() ? RegistrableDomain::ofUrl((string) $source->url)
                : ($source->on_movement_site === true ? self::movementSiteOf((string) $source->url) : null);
            if ($domain !== null) {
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
