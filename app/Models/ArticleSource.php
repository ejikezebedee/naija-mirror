<?php

namespace App\Models;

use App\Services\Newsroom\DeskSections;
use App\Services\Newsroom\IndependentOutlets;
use App\Services\Newsroom\PublicCopy;
use App\Services\Newsroom\ReaderText;
use App\Services\Newsroom\RegistrableDomain;
use App\Services\Newsroom\SiteUnlinkedPages;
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

    /** What readers see beside the source: the website of a club, league or federation (config/football.php) is no media report. */
    public function kindLabel(): string
    {
        $domain = $this->source_type === 'media' && filled($this->url) ? strtolower((string) RegistrableDomain::ofUrl($this->url)) : '';
        $official = $domain !== '' && (isset(config('football.clubs', [])[$domain]) || isset(config('football.bodies', [])[$domain]));

        return $official ? 'Official website' : (self::TYPES[$this->source_type] ?? 'Source');
    }

    protected $fillable = ['article_id', 'title', 'url', 'public_url', 'publisher', 'outlet', 'source_type', 'accessed_on', 'published_on', 'on_movement_site', 'verified_by', 'verified_at', 'verification_note', 'position'];

    protected function casts(): array
    {
        return ['accessed_on' => 'date', 'published_on' => 'date', 'on_movement_site' => 'boolean', 'verified_at' => 'datetime'];
    }

    /**
     * After a source is saved or deleted:
     * - the site's set of pages shown unlinked (profile links are checked against it) is worked out again
     *   (SiteUnlinkedPages);
     * - which websites are a movement's decides which addresses structured data may carry (App\Services\Seo\MovementUrlGuard
     *   keeps that list in ContentCache under the content version). So adding, changing or removing a marked source, or a
     *   mark itself, bumps the version, also for a story that is not public yet.
     */
    protected static function booted(): void
    {
        static::saved(function (self $source): void {
            SiteUnlinkedPages::changed();
            if ($source->on_movement_site === true || $source->wasChanged('on_movement_site')) {
                app(\App\Services\ContentCache::class)->bump();
            }
        });
        static::deleted(function (self $source): void {
            SiteUnlinkedPages::changed();
            if ($source->on_movement_site === true) {
                app(\App\Services\ContentCache::class)->bump();
            }
        });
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
        $movementDomains ??= self::movementDomainsIn($siblings);
        if ($this->unlinkedOnItsOwn($movementDomains)) {
            return true;
        }
        // A link to a page another source of the story keeps unlinked (a media report given the address of the movement's
        // post at https://m.facebook.com/ipob/posts/2, say) would undo that: it is shown unlinked too, with the neutral note
        // (follow-up review of PR 62, item 4). The same page in any of its written forms (ReaderText::pagesOf), and pages
        // under a source unlinked that way too (sixth review of PR 64): shownUnlinkedPagesIn().
        return filled($this->url) && self::onUnlinkedPage((string) $this->url, $siblings, $movementDomains);
    }

    /** How many times unlinkedOnItsOwn() worked its answer out in this process, so a test can bound the work of a page. @internal */
    public static int $ownChecks = 0;

    /** How many sources listFingerprint() read in this process, so a test can bound the work of a page. @internal */
    public static int $listReads = 0;

    /**
     * What a list of a story's sources is worked out from (which sources, and the columns the unlinked rules read, as
     * stored, without the model's casts: seventh review of PR 64, F6, where reading them through the model for every
     * source of every list made /corrections take 11 seconds), and the movement list.
     *
     * @param  list<ArticleSource>  $list
     */
    public static function listFingerprint(array $list): string
    {
        self::$listReads += count($list);
        $rows = [config('autonomist_movements.movement_domains'), config('autonomist_movements.watch')];
        foreach ($list as $source) {
            $a = $source->getAttributes();
            $rows[] = [spl_object_id($source), $a['url'] ?? null, $a['on_movement_site'] ?? null, $a['movement_mark_by'] ?? null, $a['source_type'] ?? null, $a['publisher'] ?? null];
        }

        return md5((string) json_encode($rows));
    }

    /** unlinkedOnItsOwn() answers, per source and what they were worked out from. @var \WeakMap<ArticleSource, array{0: string, 1: bool}>|null */
    private static ?\WeakMap $ownAnswers = null;

    /** @var \WeakMap<object, array{0: string, 1: array<string, string>}>|null */
    private static ?\WeakMap $unlinkedPages = null;

    /**
     * Whether $url is, in any of its written forms (ReaderText::pagesOf), the page of one of $siblings shown unlinked on
     * its own: a linked source or a public copy there would undo that (follow-up review of PR 62, item 4 and P2).
     *
     * @param  iterable<ArticleSource>  $siblings
     * @param  list<string>  $movementDomains  movementDomainsIn($siblings)
     */
    public static function onUnlinkedPage(string $url, iterable $siblings, array $movementDomains): bool
    {
        return self::unlinkedPageOf($url, $siblings, $movementDomains) !== null;
    }

    /**
     * The page (its first written form) of one of $siblings shown unlinked on its own that $url is, or is under
     * ("twitter.com/ipobusa/status/1" is under the account "twitter.com/ipobusa"), in any written form
     * (ReaderText::pageOfUrl, the rule text and profile links use too); null when it is none.
     *
     * @param  iterable<ArticleSource>  $siblings
     * @param  list<string>  $movementDomains  movementDomainsIn($siblings)
     */
    public static function unlinkedPageOf(string $url, iterable $siblings, array $movementDomains): ?string
    {
        return ReaderText::pageOfUrl($url, self::shownUnlinkedPagesIn($siblings, $movementDomains));
    }

    /**
     * The pages (every written form, each with the first written form of its source's page) of every source of a story
     * that readers see unlinked: the one set the story page, text and links (ReaderText::forSources), a linked source, a
     * public copy and the site list for profile links (SiteUnlinkedPages) all use.
     *
     * Worked out as a fixed point (sixth review of PR 64): the sources unlinked on their own, then every source whose
     * address is, or is under, one of their pages, then every source on one of those sources' pages, until none is added.
     * A media report at "twitter.com/ipobusa/status/1", under the unlinked account "twitter.com/ipobusa", is unlinked, so
     * its other spellings ("x.com/i/status/1", which names no account) are kept unlinked too.
     *
     * Worked out once per list of sources: a page asks for each source (follow-up review of PR 62, R2: a story with 60
     * sources took six seconds). A list that is an object (a story's collection) keeps its answer while its sources are
     * unchanged.
     *
     * @param  iterable<ArticleSource>  $siblings
     * @param  list<string>  $movementDomains  movementDomainsIn($siblings)
     * @return array<string, string>
     */
    public static function shownUnlinkedPagesIn(iterable $siblings, array $movementDomains): array
    {
        $list = is_array($siblings) ? array_values($siblings) : iterator_to_array($siblings, false);
        $fingerprint = implode('|', $movementDomains)."\n".self::listFingerprint($list);
        if (is_object($siblings) && ($known = (self::$unlinkedPages ??= new \WeakMap)[$siblings] ?? null) !== null && $known[0] === $fingerprint) {
            return $known[1];
        }
        $waiting = [];
        $urls = [];
        foreach ($list as $sibling) {
            if (! filled($sibling->url)) {
                continue;
            }
            if ($sibling->unlinkedOnItsOwn($movementDomains)) {
                $urls[] = (string) $sibling->url;
            } else {
                $waiting[] = (string) $sibling->url;
            }
        }
        $pages = ReaderText::pageSetOf($urls);
        do {
            $added = [];
            foreach ($waiting as $i => $url) {
                if (ReaderText::pageOfUrl($url, $pages) !== null) {
                    $added[] = $url;
                    unset($waiting[$i]);
                }
            }
            $pages += ReaderText::pageSetOf($added);
        } while ($added !== []);
        if (is_object($siblings)) {
            self::$unlinkedPages[$siblings] = [$fingerprint, $pages];
        }

        return $pages;
    }

    /**
     * Whether this source is shown unlinked for what it is, whatever the story's other sources link to: a movement's
     * statement, a marked source, a publisher naming a watched movement, a page on a movement's website, or an address
     * naming one (isShownUnlinked()).
     *
     * @param  list<string>  $movementDomains  movementDomainsIn() of the story's sources
     */
    public function unlinkedOnItsOwn(array $movementDomains): bool
    {
        // Worked out once per source for one page (third review of PR 64, F3), again when the source, the story's movement
        // websites or the movement list change.
        $from = implode('|', $movementDomains)."\n".$this->url."\n".var_export($this->on_movement_site, true).' '.$this->source_type."\n".$this->publisher
            ."\n".json_encode([config('autonomist_movements.movement_domains'), config('autonomist_movements.watch')]);
        $known = (self::$ownAnswers ??= new \WeakMap)[$this] ?? null;
        if ($known !== null && $known[0] === $from) {
            return $known[1];
        }
        self::$ownChecks++;
        $answer = $this->isMovementStatement() || $this->on_movement_site === true || DeskSections::watchedIn((string) $this->publisher) !== []
            || $this->onMovementWebsite($movementDomains) || $this->addressNamesMovementSite($movementDomains);
        self::$ownAnswers[$this] = [$from, $answer];

        return $answer;
    }

    /**
     * Whether the source's own address names a movement website other than as its own website (round 8 of PR 62:
     * https://punchng.com/live?via=ipob.org), in its path, query, fragment or inside its host (PublicCopy::namedInAddress,
     * the public copy's check). Refused when the source is saved; checked again here because a website can be marked as a
     * movement's later. Such a source is shown unlinked, with the neutral note.
     *
     * @param  list<string>  $movementDomains  movementDomainsIn() of the story's sources
     */
    public function addressNamesMovementSite(array $movementDomains): bool
    {
        return filled($this->url) && PublicCopy::namedInAddress((string) $this->url, self::readerAddresses($movementDomains)) !== null;
    }

    /**
     * Whether the source's address is on a known movement website or on one of $movementDomains (movementDomainsIn()),
     * each with its subdomains: unlinking more is safe (review of 8e29deb).
     */
    private function onMovementWebsite(array $movementDomains): bool
    {
        $host = self::exactHost($this->url);
        if ($host === null) {
            return false;
        }
        if (DeskSections::isMovementHost($host)) {
            return true;
        }
        foreach ($movementDomains as $domain) {
            if (RegistrableDomain::hostMatches($host, $domain)) {
                return true;
            }
        }

        return false;
    }

    /**
     * What readers are told about a source they see unlinked, so that they can find it themselves (owner, 2026-12-13): who
     * published it and where, in plain words. A movement's statement keeps its attribution ("Statement by IPOB") and
     * says "on its own website" only when that is known. Another source names its publisher and type, and says "on a
     * website run by a movement" only when that is known. Known means (final review of f0f844a) only: the website is on
     * the known list, or staff answered "Yes" for that exact host (claimHostsIn()), never on a shared host or a known
     * independent outlet. A mark the newsroom set from an outlet's name, or one from before staff were asked, keeps the
     * source (and its website) unlinked but tells readers nothing about who runs it. Other parts of such a website, and a
     * source unlinked only because its publisher names a movement, get the plain "(not linked)": unlinking more is safe,
     * a false claim is not. The address is never part of it (MV-10: never its address).
     *
     * @param  iterable<ArticleSource>  $siblings  the story's sources
     * @param  list<string>|null  $namedHosts  claimHostsIn($siblings), when the caller has it (one computation per page)
     * @param  list<string>|null  $addresses  readerAddresses() of the story: a publisher or "carried by" naming one is left out
     */
    public function unlinkedOrigin(iterable $siblings = [], ?array $namedHosts = null, ?array $addresses = null): string
    {
        $publisher = $addresses === null ? $this->publisher : $this->readerText('publisher', $addresses);
        $outlet = $addresses === null ? $this->outlet : $this->readerText('outlet', $addresses);
        if ($this->isMovementStatement()) {
            $who = 'Statement by '.($publisher ?: 'a movement');
            if ($this->onMovementHost() || ($this->isStaffMarked() && self::claimHostOf((string) $this->url) !== null)) {
                return $who.' on its own website';
            }
            if ($this->on_movement_site === true) {
                return $who;
            }

            return filled($outlet) && mb_strtolower(trim((string) $outlet)) !== mb_strtolower(trim((string) $publisher))
                ? $who.', as carried by '.$outlet
                : $who;
        }
        $what = ($publisher ? $publisher.' ' : '').'('.(self::TYPES[$this->source_type] ?? 'Source').')';
        $named = $namedHosts ?? self::claimHostsIn([...$siblings, $this]);
        $host = self::exactHost($this->url);
        $movementSite = $this->onMovementHost() || ($host !== null && in_array($host, $named, true));

        return $movementSite ? $what.', on a website run by a movement' : $what;
    }

    /**
     * Whether readers are told the source is not linked because of a movement (final review of 49161a7): a movement's
     * statement, or a source on a known movement website or on a host staff answered "Yes" for (the same hosts on which
     * unlinkedOrigin() names a movement). Any other unlinked source (kept unlinked by the newsroom's outlet mark or an older
     * record, as part of such a website, or because its publisher names a movement) gets a neutral note, so that an
     * official or UN page is never presented as a movement's website.
     *
     * @param  iterable<ArticleSource>  $siblings  the story's sources
     * @param  list<string>|null  $namedHosts  claimHostsIn($siblings), when the caller has it
     */
    public function unlinkedForMovement(iterable $siblings = [], ?array $namedHosts = null): bool
    {
        if ($this->isMovementStatement() || $this->onMovementHost()) {
            return true;
        }
        $host = self::exactHost($this->url);

        return $host !== null && in_array($host, $namedHosts ?? self::claimHostsIn([...$siblings, $this]), true);
    }

    /**
     * The addresses that never appear in text readers see about a story's sources (MV-10): the known movement list and the
     * story's movement websites (movementDomainsIn()).
     *
     * @param  list<string>  $movementDomains  movementDomainsIn() of the story's sources
     * @return list<string>
     */
    public static function readerAddresses(array $movementDomains): array
    {
        $known = array_map(fn ($d) => strtolower((string) $d), (array) config('autonomist_movements.movement_domains', []));

        return array_values(array_unique([...$known, ...$movementDomains]));
    }

    /**
     * The title, publisher or "carried by" name as readers may see it, or null when it is empty or names one of $addresses
     * (final review of 49161a7): movement websites, and pages of sources readers see unlinked (ReaderText::terms()). Each is checked when it is saved, but a website can be marked as a movement's later, and
     * a story that is public keeps its sources; so it is checked again whenever it is shown, as publicCopyUrl() is.
     *
     * @param  'title'|'publisher'|'outlet'  $field
     * @param  list<string>  $addresses  ReaderText::terms() or readerAddresses() of the story
     */
    public function readerText(string $field, array $addresses): ?string
    {
        // ReaderText's own check, so a page written with a port, a trailing dot or "%2F" is read as the page it is.
        return ReaderText::ofTerms($addresses)->shown((string) $this->getAttribute($field));
    }

    /**
     * The story's sources whose text shown to readers (title, publisher, "carried by") or own address (path, query or
     * inside the host: PublicCopy::namedInAddress, round 8 of PR 62) names one of $domains, each as '“Title” (field)', for
     * a message to staff.
     *
     * @param  iterable<ArticleSource>  $sources
     * @param  list<string>  $domains
     * @return list<string>
     */
    public static function textsNaming(iterable $sources, array $domains): array
    {
        $found = [];
        if ($domains === []) {
            return $found;
        }
        foreach ($sources as $source) {
            $fields = [];
            foreach (['title' => 'title', 'publisher' => 'publisher', 'outlet' => 'carried by'] as $field => $label) {
                if ($source->readerText($field, $domains) === null && trim((string) $source->getAttribute($field)) !== '') {
                    $fields[] = $label;
                }
            }
            if (filled($source->url) && PublicCopy::namedInAddress((string) $source->url, $domains) !== null) {
                $fields[] = 'address';
            }
            if ($fields !== []) {
                $found[] = '“'.\Illuminate\Support\Str::limit((string) $source->title, 80).'” ('.implode(', ', $fields).')';
            }
        }

        return array_values(array_unique($found));
    }

    /** Whether the source's own address is on a known movement website (config autonomist_movements.movement_domains). */
    private function onMovementHost(): bool
    {
        $host = $this->url ? parse_url((string) $this->url, PHP_URL_HOST) : null;

        return is_string($host) && DeskSections::isMovementHost($host);
    }

    /**
     * The host of an address as compared for marks: lower case, without a trailing dot or a leading "www.", and with
     * Blogspot's country addresses read as blogspot.com (radiobiafra.blogspot.com.ng is radiobiafra.blogspot.com).
     */
    public static function exactHost(?string $url): ?string
    {
        $host = $url ? parse_url($url, PHP_URL_HOST) : null;
        if (! is_string($host) || $host === '') {
            return null;
        }

        return RegistrableDomain::normalHost($host);
    }

    /**
     * Whether a mark on $host can say nothing about who runs it: a shared host (WHOLE_HOST_PLATFORMS and their
     * subdomains), a platform's own root (PLATFORM_ROOTS), or a known independent outlet (IndependentOutlets, review of
     * 8e29deb: a page of the BBC naming a movement's leader never makes the BBC a movement's website).
     */
    private static function neverMovementRun(string $host): bool
    {
        if (in_array($host, self::PLATFORM_ROOTS, true) || IndependentOutlets::of('https://'.$host.'/') !== null) {
            return true;
        }
        foreach (self::WHOLE_HOST_PLATFORMS as $platform) {
            if (RegistrableDomain::hostMatches($host, $platform)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The website a mark "on a movement's own website" keeps unlinked, for a source at $url (review of 8e29deb): its
     * registrable domain with every subdomain (www.biafra-voice.net covers news.biafra-voice.net; radio.biafra-free.net
     * covers biafra-free.net), but on a per-site platform only that site (radiobiafra.medium.com, biafranews.substack.com),
     * and nothing on a shared host, a platform root or a known independent outlet (neverMovementRun()). Unlinking more is
     * safe; what readers are told is narrower (claimHostOf()).
     */
    public static function movementSiteOf(string $url): ?string
    {
        $host = self::exactHost($url);
        if ($host === null || self::neverMovementRun($host)) {
            return null;
        }
        $domain = RegistrableDomain::of($host);
        if ($domain === null) {
            return $host;
        }
        if (in_array($domain, self::PLATFORM_ROOTS, true)) {
            $labels = explode('.', substr($host, 0, -strlen('.'.$domain)));

            return end($labels).'.'.$domain;
        }

        return $domain;
    }

    /**
     * The exact host on which readers may be told "on a website run by a movement", for a source named for a movement
     * (review of 23ca2da): never on a shared host, a platform root or a known independent outlet.
     */
    public static function claimHostOf(string $url): ?string
    {
        $host = self::exactHost($url);

        return $host === null || self::neverMovementRun($host) ? null : $host;
    }

    /**
     * Whether the mark "on a movement's own website" can never be removed by staff (final reviews of 3dbdfbe and
     * f0f844a): the website is on the known movement list, or the mark was not set by a staff answer (the newsroom's
     * mark from an outlet's name, or a record from before staff were asked), except on a known independent outlet.
     * Removing such a mark could make a movement's website a link again; it never tells readers who runs the website
     * (unlinkedOrigin()). Names typed in the editor never make a mark: staff answer instead.
     */
    public function markedByRule(): bool
    {
        return $this->onMovementHost()
            || ($this->on_movement_site === true && $this->movement_mark_by !== 'staff' && ! $this->onIndependentOutlet());
    }

    /** Whether staff answered "Yes, it is the movement's own website": the only mark readers are told about. */
    public function isStaffMarked(): bool
    {
        return $this->on_movement_site === true && $this->movement_mark_by === 'staff';
    }

    /** Whether this source's website is kept from readers as a movement's: the mark, or the known list. */
    public function isMarkedMovementSite(): bool
    {
        return $this->on_movement_site === true || $this->onMovementHost();
    }

    private function onIndependentOutlet(): bool
    {
        return $this->url !== null && $this->url !== '' && IndependentOutlets::of((string) $this->url) !== null;
    }

    /**
     * Whether the editor must answer "Is this website run by the movement?" before saving a source (final reviews of
     * 3dbdfbe and f0f844a): a movement's statement, or a source of any type whose publisher names a watched movement, on
     * a website that is not on the known list, not a shared host and not a known independent outlet. Nothing is guessed
     * from the name.
     */
    public static function needsMovementSiteAnswer(string $type, ?string $publisher, ?string $url): bool
    {
        if (blank($url) || ($type !== 'movement_statement' && DeskSections::watchedIn((string) $publisher) === [])) {
            return false;
        }
        $host = parse_url((string) $url, PHP_URL_HOST);

        return is_string($host) && ! DeskSections::isMovementHost($host) && self::claimHostOf((string) $url) !== null;
    }

    /**
     * The exact hosts on which unlinkedOrigin() may say "on a website run by a movement": those of the story's sources
     * staff answered "Yes" for (isStaffMarked(); final review of f0f844a: never the newsroom's outlet-name mark or an
     * older record), never a shared host, a platform root or a known independent outlet (claimHostOf()). The known list
     * is added by unlinkedOrigin().
     *
     * @param  iterable<ArticleSource>  $sources
     * @return list<string>
     */
    public static function claimHostsIn(iterable $sources): array
    {
        $hosts = [];
        foreach ($sources as $source) {
            if ($source->url && $source->isStaffMarked() && ($host = self::claimHostOf((string) $source->url)) !== null) {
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
        $movementDomains ??= self::movementDomainsIn($siblings);
        $domains = array_values(array_unique([...$movementDomains, ...self::movementDomainsIn([$this])]));

        if (PublicCopy::problem((string) $this->public_url, $this->url, $domains) !== null) {
            return null;
        }

        // Never the page of another source readers see unlinked (follow-up review of PR 62, P2).
        return self::onUnlinkedPage((string) $this->public_url, $siblings, $movementDomains) ? null : (string) $this->public_url;
    }

    /** The website of an address as readers see it ("vanguardngr.com"), for the public copy's link text. */
    public static function shownHost(string $url): string
    {
        return (string) preg_replace('/^www\./i', '', strtolower((string) parse_url($url, PHP_URL_HOST)));
    }

    /**
     * The websites of a story's sources that are run by a movement, each covering its subdomains: the registrable domain
     * of a source on a known movement website, and the website (movementSiteOf(), review of 8e29deb: its registrable
     * domain, one site on a per-site platform, nothing on a shared host or a known independent outlet) of a source marked
     * as on a movement's site (isMarkedMovementSite(): the newsroom's mark or a staff answer "Yes"). A name a person types
     * never makes a website the movement's (final review of 3dbdfbe); it only unlinks that one source. The one rule for
     * isShownUnlinked(), the editor's public copy check and publicCopyUrl(). The known list itself (config
     * autonomist_movements.movement_domains) is added by PublicCopy::problem and isShownUnlinked().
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
