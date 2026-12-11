<?php

namespace App\Services\Newsroom;

use App\Models\Category;
use App\Models\Setting;

/**
 * Where the automated desk may file, and the movement rules (config newsroom_api.sections and
 * autonomist_movements.watch / movement_domains; global coverage, owner's request of 2026-12-11):
 *  - `allowed`: the sections it may use, and their sub-sections;
 *  - `owner_switched`: sections the owner must switch on first (Autonomist Movements: the owner's Movements desk switch,
 *    setting `newsroom.ai_movements_desk` on the newsroom screen, movementsDeskOn(); NEWSROOM_MOVEMENTS_DESK is only its
 *    default while no setting exists);
 *  - movement stories (isMovementStory: filed in the movements section or a sub-section, marked `movement: true`, or
 *    naming a watched movement): refused while the movements switch is off, whatever the section; when it is on, they
 *    must be marked, need every claim on two different websites not run by a movement unless the claim is attributed
 *    to a movement and rests on its own statement (G3, owner decision of 2026-12-12), the neutrality checklist, no
 *    opinion, and go to Review for a person to approve only while movement_human_review is on (NewsroomPublisher);
 *  - `all_claims_corroborated`, `no_opinion`: further sections with those rules.
 * Gate G7 refuses a package filed against these rules; GET /status lists them so the PC can plan.
 */
final class DeskSections
{
    /** The top-level section of a section slug (itself, or its parent), or null when the section does not exist. */
    public static function root(string $slug): ?string
    {
        $category = Category::query()->where('slug', $slug)->first(['id', 'slug', 'parent_id']);
        if ($category === null) {
            return null;
        }

        return $category->parent_id ? (string) Category::query()->whereKey($category->parent_id)->value('slug') : $category->slug;
    }

    /** @return list<string> the sections (and their sub-sections) the desk may file into */
    public static function allowed(): array
    {
        return array_values((array) config('newsroom_api.sections.allowed', []));
    }

    /** @return list<string> sections the owner has not switched on (only a real true opens one) */
    public static function closed(): array
    {
        $switches = (array) config('newsroom_api.sections.owner_switched', []);
        $movements = (string) config('newsroom_api.sections.movements_section');
        if (array_key_exists($movements, $switches)) {
            $switches[$movements] = self::movementsDeskOn();
        }

        return array_keys(array_filter($switches, fn ($on) => $on !== true));
    }

    /**
     * The owner's Movements desk switch (owner decision of 2026-12-12, MV-1): the setting `newsroom.ai_movements_desk`
     * from the newsroom screen, read from the database on every call (never from the settings cache, like the desk's own
     * switch); while no setting exists, the configured default (NEWSROOM_MOVEMENTS_DESK). Only a real true opens it.
     */
    public static function movementsDeskOn(): bool
    {
        $default = ((array) config('newsroom_api.sections.owner_switched', []))[(string) config('newsroom_api.sections.movements_section')] ?? false;

        return Setting::uncached('newsroom.ai_movements_desk', $default === true) === true;
    }

    /** Whether the owner has switched movement stories on (the movements section's switch). */
    public static function movementsOpen(): bool
    {
        return ! in_array((string) config('newsroom_api.sections.movements_section'), self::closed(), true);
    }

    /**
     * The watched movement names and acronyms (config autonomist_movements.watch) that the package's reader-facing text
     * (headline, summary, body, claims, quotations) contains.
     *
     * @param  array<string, mixed>  $p
     * @return list<string>
     */
    public static function watchedTerms(array $p): array
    {
        $parts = [(string) ($p['headline'] ?? ''), (string) ($p['summary'] ?? ''), (string) ($p['body'] ?? '')];
        foreach ((array) ($p['claims'] ?? []) as $claim) {
            $parts[] = is_array($claim) ? (string) ($claim['text'] ?? '') : '';
        }
        foreach ((array) ($p['quotes'] ?? []) as $quote) {
            $parts[] = is_array($quote) ? (string) ($quote['text'] ?? '') : '';
        }
        // NFKC folds look-alike letters (full-width, ligatures); invisible characters are removed so they cannot split a word.
        $text = implode("\n", $parts);
        $text = class_exists(\Normalizer::class) ? (string) \Normalizer::normalize($text, \Normalizer::FORM_KC) : $text;
        $text = (string) preg_replace('/[\x{00AD}\x{200B}-\x{200F}\x{2060}-\x{2064}\x{FEFF}]/u', '', $text);

        $found = [];
        foreach ((array) config('autonomist_movements.watch.names', []) as $name) {
            if (preg_match('/(?<![\p{L}\p{N}])'.preg_quote((string) $name, '/').'/iu', $text) === 1) {
                $found[] = (string) $name;
            }
        }
        foreach ((array) config('autonomist_movements.watch.acronyms', []) as $acronym) {
            if (preg_match('/(?<![\p{L}\p{N}])'.preg_quote((string) $acronym, '/').'(?![\p{L}\p{N}])/u', $text) === 1) {
                $found[] = (string) $acronym;
            }
        }

        return $found;
    }

    /**
     * Whether the package is a movement story: filed in the movements section (or a sub-section), marked
     * `movement: true`, or naming a watched movement.
     *
     * @param  array<string, mixed>  $p
     */
    public static function isMovementStory(array $p): bool
    {
        return ($p['movement'] ?? null) === true || self::inMovementsSection($p) || self::watchedTerms($p) !== [];
    }

    /** @param  array<string, mixed>  $p */
    private static function inMovementsSection(array $p): bool
    {
        $slug = (string) ($p['section'] ?? '');
        $root = self::root($slug);

        return $root !== null && in_array((string) config('newsroom_api.sections.movements_section'), [$slug, $root], true);
    }

    /**
     * Whether a package source is a movement's own statement (type `movement_statement`, owner decision of 2026-12-12):
     * allowed only in a movement story while the movements desk is on, never an independent website, never linked.
     *
     * @param  array<string, mixed>  $source
     */
    public static function isMovementStatement(array $source): bool
    {
        return ($source['type'] ?? null) === 'movement_statement';
    }

    /**
     * Whether a source is run by a movement: marked as a movement's statement, or on a movement website.
     *
     * @param  array<string, mixed>  $source
     */
    public static function isMovementSource(array $source): bool
    {
        $host = parse_url((string) ($source['url'] ?? ''), PHP_URL_HOST);

        return self::isMovementStatement($source) || (is_string($host) && self::isMovementHost($host));
    }

    /** Whether a host belongs to a website run by a movement (config autonomist_movements.movement_domains). */
    public static function isMovementHost(string $host): bool
    {
        foreach ((array) config('autonomist_movements.movement_domains', []) as $domain) {
            if (RegistrableDomain::hostMatches($host, (string) $domain)) {
                return true;
            }
        }

        return false;
    }

    /**
     * G7 reasons for a package: outside the allowed sections, in a section the owner has not switched on, a movement
     * story while movement stories are closed or without `movement: true`, or an opinion piece where none is allowed.
     *
     * @param  array<string, mixed>  $p
     * @return list<string>
     */
    public static function problems(array $p): array
    {
        $reasons = [];
        $slug = (string) ($p['section'] ?? '');
        $root = self::root($slug);
        $names = $root === null ? [] : array_unique([$slug, $root]);
        if ($root !== null && array_intersect($names, self::allowed()) === []) {
            $reasons[] = 'the automated desk may not file in section "'.$slug.'"; allowed: '.implode(', ', self::allowed()).' (and their sub-sections)';
        }
        if (array_intersect($names, self::closed()) !== []) {
            $reasons[] = 'section "'.$slug.'" is closed to the automated desk until the owner switches it on (see docs/newsroom/COVERAGE-DECISIONS.md)';
        }

        $movement = self::isMovementStory($p);
        $terms = self::watchedTerms($p);
        $what = 'this is a story about a separatist or autonomist movement'.($terms !== [] ? ' (it names: '.implode(', ', $terms).')' : '');
        if ($movement && ! self::movementsOpen() && ! self::inMovementsSection($p)) {
            $reasons[] = $what.'; the automated desk may not file movement stories in any section until the owner switches them on (the Movements desk switch on the newsroom screen, see docs/newsroom/COVERAGE-DECISIONS.md)';
        }
        if ($movement && self::movementsOpen() && ($p['movement'] ?? null) !== true) {
            $reasons[] = $what.': set "movement": true so the movement rules apply openly';
        }
        $noOpinion = $movement || array_intersect($names, (array) config('newsroom_api.sections.no_opinion', [])) !== [];
        if (($p['kind'] ?? null) === 'opinion' && $noOpinion) {
            $reasons[] = 'the automated desk writes no editorials '.($movement ? 'about separatist or autonomist movements' : 'in section "'.$slug.'"').': use news, analysis or explainer';
        }

        return $reasons;
    }

    /**
     * Whether every claim of this package needs two different websites (G3), not only the consequential ones: every
     * movement story, and stories in an all_claims_corroborated section.
     *
     * @param  array<string, mixed>  $p
     */
    public static function allClaimsCorroborated(array $p): bool
    {
        if (self::isMovementStory($p)) {
            return true;
        }
        $slug = (string) ($p['section'] ?? '');
        $root = self::root($slug);

        return $root !== null && array_intersect(array_unique([$slug, $root]), (array) config('newsroom_api.sections.all_claims_corroborated', [])) !== [];
    }

    /**
     * Whether an accepted package goes to Review for a person to approve, instead of being published: every movement
     * story while movement_human_review is on.
     *
     * @param  array<string, mixed>  $p
     */
    public static function needsHumanReview(array $p): bool
    {
        return (bool) config('newsroom_api.sections.movement_human_review', false) && self::isMovementStory($p);
    }

    /** @return array{allowed: list<string>, closed: list<string>, movements_open: bool, movements_desk: bool, movement_human_review: bool, movement_rules: list<string>, all_claims_corroborated: list<string>, no_opinion: list<string>, max_countries: int} for GET /status */
    public static function status(): array
    {
        $review = (bool) config('newsroom_api.sections.movement_human_review', false);

        return [
            'allowed' => self::allowed(),
            'closed' => self::closed(),
            'movements_open' => self::movementsOpen(),
            // The owner's Movements desk switch (MV-1); the PC runs the movements desk step only when it is true.
            'movements_desk' => self::movementsDeskOn(),
            'movement_human_review' => $review,
            'movement_rules' => [
                'a movement story is one in the movements section, marked "movement": true, or naming a watched movement; while movements_open is false the server refuses it in every section',
                'mark every movement story "movement": true',
                'a movement\'s own publication may be a source only in a movement story: "type": "movement_statement" and "movement": "<its name>"; it is fetched and its excerpt must be on the page, it never counts as an independent website and it is never linked to readers (no link to it in the body; readers see "Statement by <movement> (not linked)"); movement websites are refused in every other package',
                'a claim with "attributed_to": "<movement>" rests on that movement\'s statement and must say so in its own text; every sentence of the headline, summary and body that carries it attributes it (said, claimed, alleged, according to ...), and the headline of a story that carries a movement\'s claim attributes it',
                'every other claim needs two different websites not run by a movement; every quotation needs two different websites, or the movement\'s own statement when they are its words',
                'when every source is run by a movement, or a movement\'s claim rests only on its own statement, the body says "The Naija Mirror could not independently confirm ..."',
                'the full neutrality checklist; no opinion; no loaded or celebratory words in the desk\'s own voice',
                $review
                    ? 'an accepted movement story goes to Review: a person approves it before it is published'
                    : 'an accepted movement story is published like any other, within the daily limit and the movement daily limit',
            ],
            'all_claims_corroborated' => array_values((array) config('newsroom_api.sections.all_claims_corroborated', [])),
            'no_opinion' => array_values((array) config('newsroom_api.sections.no_opinion', [])),
            'max_countries' => (int) config('newsroom_api.max_countries'),
        ];
    }
}
