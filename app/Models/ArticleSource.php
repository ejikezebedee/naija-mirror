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

    protected $fillable = ['article_id', 'title', 'url', 'public_url', 'publisher', 'outlet', 'source_type', 'accessed_on', 'published_on', 'on_movement_site', 'movement_mark_by', 'verified_by', 'verified_at', 'verification_note', 'position'];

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
     * Shared hosts (reviews of 7639314 and 23ca2da): many unrelated people publish under one host and its subdomains
     * (facebook.com/ipob, m.youtube.com, podcasts.apple.com, vimeo.com/radiobiafra), so a mark "on a movement's own
     * website" on one of their pages makes no website the movement's (movementSiteOf()). A host on the known movement
     * list still counts. The list need not be complete: a mark only ever covers its exact host.
     */
    public const WHOLE_HOST_PLATFORMS = [
        'facebook.com', 'fb.com', 'fb.watch', 'instagram.com', 'x.com', 'twitter.com', 'youtube.com', 'youtu.be', 'tiktok.com', 't.me',
        'telegram.org', 'telegram.me', 'whatsapp.com', 'wa.me', 'linkedin.com', 'threads.net', 'soundcloud.com', 'spotify.com',
        'reddit.com', 'google.com', 'apple.com', 'vimeo.com', 'mixlr.com', 'zeno.fm', 'rumble.com', 'dailymotion.com', 'patreon.com',
        'linktr.ee', 'vk.com', 'odysee.com', 'bitchute.com', 'open.substack.com', 'scribd.com', 'issuu.com', 'archive.org',
        'anchor.fm', 'podbean.com', 'buzzsprout.com', 'audiomack.com', 'boomplay.com', 'blogger.com',
    ];

    /**
     * Platform roots (review of 23ca2da): the platform's own host is never a movement's website, while each of its sites
     * has a host of its own (radiobiafra.medium.com, biafranews.substack.com) that a mark covers exactly.
     */
    public const PLATFORM_ROOTS = [
        'medium.com', 'substack.com', 'blogspot.com', 'wordpress.com', 'tumblr.com', 'wixsite.com', 'weebly.com', 'github.io',
        'gitlab.io', 'pages.dev', 'workers.dev', 'netlify.app', 'vercel.app', 'web.app', 'firebaseapp.com', 'herokuapp.com',
        'onrender.com', 'carrd.co', 'webflow.io', 'squarespace.com', 'ghost.io', 'mystrikingly.com', 'jimdosite.com',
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

    /**
     * Whether the source's address is on a known movement website (or a subdomain of one) or is exactly one of the hosts
     * in $movementDomains (movementDomainsIn(): a mark covers its exact host only).
     */
    private function onMovementWebsite(array $movementDomains): bool
    {
        $host = self::exactHost($this->url);
        if ($host === null) {
            return false;
        }

        return DeskSections::isMovementHost($host) || in_array($host, $movementDomains, true);
    }

    /**
     * What readers are told about a source they see unlinked, so that they can find it themselves (owner, 2026-12-13): who
     * published it and where, in plain words. A movement's statement keeps its attribution ("Statement by IPOB") and
     * says whether it sits on the movement's own website or was carried by another outlet. Another source names its
     * publisher and type, and says "on a website run by a movement" only when that is known (review of 23ca2da): the
     * website is on the known list, or its exact host is that of a source named for a movement (isMovementNamed(): the
     * newsroom's outlet or a media report's publisher names one). A page unlinked only because a person marked its
     * website, or a sibling of such a page, gets the plain "(not linked)" with no claim: unlinking more is safe, a false
     * claim is not. The address is never part of it (MV-10: never its address).
     *
     * @param  iterable<ArticleSource>  $siblings  the story's sources
     * @param  list<string>|null  $namedHosts  movementNamedHostsIn($siblings), when the caller has it (one computation per page)
     */
    public function unlinkedOrigin(iterable $siblings = [], ?array $namedHosts = null): string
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
        $named = $namedHosts ?? self::movementNamedHostsIn([...$siblings, $this]);
        $host = self::exactHost($this->url);
        $movementSite = $this->onMovementHost() || ($host !== null && in_array($host, $named, true));

        return $movementSite ? $what.', on a website run by a movement' : $what;
    }

    /** Whether the source's own address is on a known movement website (config autonomist_movements.movement_domains). */
    private function onMovementHost(): bool
    {
        $host = $this->url ? parse_url((string) $this->url, PHP_URL_HOST) : null;

        return is_string($host) && DeskSections::isMovementHost($host);
    }

    /** The host of an address as compared for marks: lower case, without a trailing dot or a leading "www.". */
    public static function exactHost(?string $url): ?string
    {
        $host = $url ? parse_url($url, PHP_URL_HOST) : null;
        if (! is_string($host) || $host === '') {
            return null;
        }

        return (string) preg_replace('/^www\./', '', rtrim(strtolower($host), '.'));
    }

    /**
     * The website a mark "on a movement's own website" makes the movement's, for a source at $url (review of 23ca2da):
     * its exact host (biafra-voice.net, radiobiafra.medium.com, biafranews.substack.com), never its parent domain; null
     * on a shared host (WHOLE_HOST_PLATFORMS and their subdomains) or a platform's own root (PLATFORM_ROOTS), where many
     * unrelated people publish. Only the known movement list (config) covers a whole domain and its subdomains.
     */
    public static function movementSiteOf(string $url): ?string
    {
        $host = self::exactHost($url);
        if ($host === null || in_array($host, self::PLATFORM_ROOTS, true)) {
            return null;
        }
        foreach (self::WHOLE_HOST_PLATFORMS as $platform) {
            if (RegistrableDomain::hostMatches($host, $platform)) {
                return null;
            }
        }

        return $host;
    }

    /**
     * Whether this source is named for a movement, so that its own website is the movement's by rule (review of
     * 23ca2da): the newsroom marked it (its outlet, the website's own name, names a movement, or a statement sits on a
     * known movement website: any mark not set by staff); or it is a media report whose publisher (for a media report,
     * the website's own name) names a watched movement ("Radio Biafra"), recomputed rather than read from the column.
     */
    public function isMovementNamed(): bool
    {
        return ($this->on_movement_site === true && $this->movement_mark_by !== 'staff')
            || ($this->source_type === 'media' && DeskSections::watchedIn((string) $this->publisher) !== []);
    }

    /**
     * Whether the mark "on a movement's own website" follows from a rule and so can never be removed by staff: the
     * source is named for a movement (isMovementNamed()) or its address is on the known movement list.
     */
    public function markedByRule(): bool
    {
        return $this->isMovementNamed() || $this->onMovementHost();
    }

    /** Whether this source's website is kept from readers as a movement's: the mark, or a rule that gives it. */
    public function isMarkedMovementSite(): bool
    {
        return $this->on_movement_site === true || $this->markedByRule();
    }

    /**
     * The exact hosts of the story's sources named for a movement (isMovementNamed()), on which unlinkedOrigin() may say
     * "on a website run by a movement".
     *
     * @param  iterable<ArticleSource>  $sources
     * @return list<string>
     */
    public static function movementNamedHostsIn(iterable $sources): array
    {
        $hosts = [];
        foreach ($sources as $source) {
            if ($source->url && $source->isMovementNamed() && ($host = self::movementSiteOf((string) $source->url)) !== null) {
                $hosts[] = $host;
            }
        }

        return array_values(array_unique($hosts));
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
     * The websites of a story's sources that are run by a movement: the registrable domain of a source on a known
     * movement website, and the exact host (movementSiteOf(), review of 23ca2da) of a source marked as on a movement's
     * site (isMarkedMovementSite(): the newsroom's mark, a staff mark, or a media report whose publisher names a movement).
     * A name a person types for another type (the editor's "Publisher or originator" of an interview, which may be the
     * person interviewed) never makes a website the movement's, and a mark on a shared host gives nothing. The one rule
     * for isShownUnlinked(), the editor's public copy check and publicCopyUrl(). The known list itself (config autonomist_movements.movement_domains) is added by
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
                : ($source->isMarkedMovementSite() ? self::movementSiteOf((string) $source->url) : null);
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
