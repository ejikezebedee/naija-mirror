<?php

namespace App\Services\Newsroom;

use App\Models\ArticleSource;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The site's movement websites (ArticleSource::movementDomainsIn of every story) and every page a story shows unlinked
 * (each written form, with the first written form of its source's address: ReaderText::pageSetOf): what a staff profile
 * link, which belongs to no one story, is checked against (ProfileLinks; MV-10).
 *
 * Reviews of PR 64:
 * - Every source of every story is read, and a source counts by ArticleSource::unlinkedOnItsOwn() itself, the rule the
 *   story page uses; nothing is picked out first with a looser search (fourth review, C1).
 * - Kept in the cache under one fixed key, with the state it was worked out from: the sources' number, last id and last
 *   change, a count of saved or deleted sources (changed()), the movement list and RULES_VERSION (C2, C4). Each story is
 *   kept with a fingerprint of its sources, so after a change only the stories that changed are worked out again (C3).
 * - Worked out again under a lock, so one request does it; a request that waits too long works it out itself. A link is
 *   never checked against a set that does not match the sources (no stale answer is used).
 */
final class SiteUnlinkedPages
{
    /** Raise when pagesOf(), platformForms() or the ArticleSource rules change, so a set from older code is never used. */
    public const RULES_VERSION = 4;

    private const KEY = 'mv10:site-unlinked';

    private const LOCK = 'mv10:site-unlinked:lock';

    private const CHANGES = 'mv10:site-unlinked:changes';

    /**
     * The set this process last read.
     *
     * @var array{rules: int, state: string, stories: array<string, array{0: string, 1: list<string>, 2: array<string, string>}>, domains: list<string>, pages: array<string, string>}|null
     */
    private static ?array $known = null;

    /** How many stories the last work-out read again (for tests). @internal */
    public static int $storiesWorkedOut = 0;

    /** A source was saved or deleted: the next get() works the set out again (once the change is committed). */
    public static function changed(): void
    {
        self::$known = null;
        DB::afterCommit(function (): void {
            self::$known = null;
            try {
                Cache::add(self::CHANGES, 0);
                Cache::increment(self::CHANGES);
            } catch (\Throwable $e) {
                // The source is saved: a cache error must not undo that. The state also changes with the sources' last change.
                report($e);
            }
        });
    }

    /**
     * The site's movement websites (registrable domains) and the written forms of every page a story shows unlinked on
     * its own, each with the first written form of its source's address.
     *
     * @return array{domains: list<string>, pages: array<string, string>}
     */
    public static function get(): array
    {
        $state = self::state();
        if (self::$known !== null && self::$known['state'] === $state) {
            return self::slice(self::$known);
        }
        $stored = self::stored();
        if ($stored !== null && $stored['state'] === $state) {
            self::$known = $stored;

            return self::slice($stored);
        }
        $workOut = function () use ($stored): array {
            $state = self::state();
            $again = self::stored() ?? $stored;
            if ($again !== null && $again['state'] === $state) {
                return $again;
            }
            $value = self::build($state, $again);
            try {
                Cache::forever(self::KEY, $value);
            } catch (\Throwable $e) {
                report($e);
            }

            return $value;
        };
        try {
            $value = Cache::lock(self::LOCK, 120)->block(15, $workOut);
        } catch (LockTimeoutException) {
            $value = $workOut();
        } catch (\Throwable $e) {
            report($e); // no lock (the cache store is down): work it out here
            $value = $workOut();
        }
        self::$known = $value;

        return self::slice($value);
    }

    /**
     * @param  array{rules: int, state: string, stories: array<string, array{0: string, 1: list<string>, 2: array<string, string>}>, domains: list<string>, pages: array<string, string>}  $value
     * @return array{domains: list<string>, pages: array<string, string>}
     */
    private static function slice(array $value): array
    {
        return ['domains' => $value['domains'], 'pages' => $value['pages']];
    }

    /** What the set is worked out from (see the class comment). */
    private static function state(): string
    {
        $sources = ArticleSource::query()->toBase()->selectRaw('count(*) as sources, max(id) as last_id, max(updated_at) as last_change')->first();
        try {
            $changes = Cache::get(self::CHANGES, 0);
        } catch (\Throwable $e) {
            report($e);
            $changes = microtime(true); // no cache: never reuse
        }

        return md5((string) json_encode([self::RULES_VERSION, (array) $sources, $changes, self::rules()]));
    }

    /** The parts of the configuration the ArticleSource rules read. */
    private static function rules(): string
    {
        return md5((string) json_encode([self::RULES_VERSION, config('autonomist_movements.movement_domains'), config('autonomist_movements.watch')]));
    }

    /** @return array{rules: int, state: string, stories: array<string, array{0: string, 1: list<string>, 2: array<string, string>}>, domains: list<string>, pages: array<string, string>}|null */
    private static function stored(): ?array
    {
        try {
            $value = Cache::get(self::KEY);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }

        // A set from code with other rules is never used (fourth review, C4).
        return is_array($value) && ($value['rules'] ?? null) === self::RULES_VERSION && is_string($value['state'] ?? null) && is_array($value['stories'] ?? null)
            && is_array($value['domains'] ?? null) && is_array($value['pages'] ?? null) ? $value : null;
    }

    /**
     * Reads every source (only the columns the rules use), story by story, and works out again only the stories whose
     * sources changed since $previous.
     *
     * @param  array{rules: int, state: string, stories: array<string, array{0: string, 1: list<string>, 2: array<string, string>}>, domains: list<string>, pages: array<string, string>}|null  $previous
     * @return array{rules: int, state: string, stories: array<string, array{0: string, 1: list<string>, 2: array<string, string>}>, domains: list<string>, pages: array<string, string>}
     */
    private static function build(string $state, ?array $previous): array
    {
        $rules = self::rules();
        $before = $previous['stories'] ?? [];
        $rowsByStory = [];
        $query = ArticleSource::query()->toBase()->select(['id', 'article_id', 'url', 'publisher', 'source_type', 'on_movement_site', 'movement_mark_by', 'updated_at'])
            ->orderBy('article_id')->orderBy('id');
        foreach ($query->lazy(2000) as $row) {
            $rowsByStory[(string) $row->article_id][] = array_values((array) $row);
        }
        $fingerprints = [];
        foreach ($rowsByStory as $articleId => $rows) {
            $fingerprints[$articleId] = md5((string) json_encode([$rules, $rows]));
        }
        unset($rowsByStory);

        $stories = [];
        $changed = [];
        foreach ($fingerprints as $articleId => $fingerprint) {
            if (isset($before[$articleId]) && $before[$articleId][0] === $fingerprint) {
                $stories[$articleId] = $before[$articleId];
            } else {
                $changed[] = $articleId;
            }
        }
        self::$storiesWorkedOut = count($changed);
        foreach (array_chunk($changed, 200) as $chunk) {
            foreach (ArticleSource::query()->whereIn('article_id', $chunk)->orderBy('id')->get()->groupBy(fn (ArticleSource $source) => (string) $source->article_id) as $articleId => $story) {
                $domains = ArticleSource::movementDomainsIn($story);
                $urls = [];
                foreach ($story as $source) {
                    if (filled($source->url) && $source->unlinkedOnItsOwn($domains)) {
                        $urls[] = (string) $source->url;
                    }
                }
                $stories[$articleId] = [$fingerprints[$articleId] ?? '', $domains, ReaderText::pageSetOf($urls)];
            }
        }

        $domains = [];
        $pages = [];
        foreach ($stories as $story) {
            array_push($domains, ...$story[1]);
            $pages += $story[2];
        }

        return ['rules' => self::RULES_VERSION, 'state' => $state, 'stories' => $stories, 'domains' => array_values(array_unique($domains)), 'pages' => $pages];
    }
}
