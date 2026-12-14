<?php

namespace App\Services\Newsroom;

use App\Models\ArticleSource;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The site's movement websites (ArticleSource::movementDomainsIn of every story) and every page a story shows unlinked
 * (each written form, ReaderText::pagesOf), as one set: what a staff profile link, which belongs to no one story, is
 * checked against (ProfileLinks; MV-10). Third review of PR 64, F2 and B4: the check read every marked source and then the
 * sources of up to 500 stories for each link, in no set order, so it was slow and could miss a newer story. Now a link's
 * own page forms are looked up in this set.
 *
 * Worked out once and kept in the cache under what it was worked out from: the number, last id and last change of the
 * sources, a count of saved or deleted sources (changed(), from ArticleSource's model events) and the movement list. A
 * change to any of them makes a new key, so a source marked or added is in the set at once.
 */
final class SiteUnlinkedPages
{
    private const KEY = 'mv10:site-unlinked:';

    private const CHANGES = 'mv10:site-unlinked:changes';

    /** The set this process last read, and what it was worked out from. @var array{0: string, 1: array{domains: list<string>, pages: array<string, true>}}|null */
    private static ?array $known = null;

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
                // The source is saved: a cache error must not undo that. The key also changes with the sources' last change.
                report($e);
            }
        });
    }

    /**
     * The site's movement websites (registrable domains, as ArticleSource::movementDomainsIn gives them) and the written
     * forms of every page a story shows unlinked on its own.
     *
     * @return array{domains: list<string>, pages: array<string, true>}
     */
    public static function get(): array
    {
        $sources = ArticleSource::query()->toBase()->selectRaw('count(*) as sources, max(id) as last_id, max(updated_at) as last_change')->first();
        try {
            $changes = Cache::get(self::CHANGES, 0);
        } catch (\Throwable $e) {
            report($e);
            $changes = microtime(true); // no cache: never reuse
        }
        $from = md5((string) json_encode([(array) $sources, $changes, config('autonomist_movements.movement_domains'), config('autonomist_movements.watch')]));
        if (self::$known !== null && self::$known[0] === $from) {
            return self::$known[1];
        }
        try {
            /** @var array{domains: list<string>, pages: array<string, true>}|null $set */
            $set = Cache::get(self::KEY.$from);
        } catch (\Throwable $e) {
            report($e);
            $set = null;
        }
        if (! is_array($set)) {
            $set = self::build();
            try {
                Cache::put(self::KEY.$from, $set, now()->addDay());
            } catch (\Throwable $e) {
                report($e);
            }
        }
        self::$known = [$from, $set];

        return $set;
    }

    /**
     * Only stories that may show a source unlinked are read: those with a movement's statement, a marked source, a
     * publisher naming a watched movement, or an address with the name of a website on the movement list in it (on it, or
     * naming it however written). A source of any other story is shown unlinked for none of the reasons
     * ArticleSource::unlinkedOnItsOwn() knows.
     *
     * @return array{domains: list<string>, pages: array<string, true>}
     */
    private static function build(): array
    {
        $known = array_values(array_filter(array_map(fn ($d) => strtolower(trim((string) $d)), (array) config('autonomist_movements.movement_domains', []))));
        $publishers = ArticleSource::query()->whereNotNull('publisher')->where('publisher', '!=', '')->distinct()->pluck('publisher')
            ->filter(fn ($publisher) => DeskSections::watchedIn((string) $publisher) !== [])->values()->all();
        $articleIds = ArticleSource::query()
            ->where(function ($query) use ($known, $publishers): void {
                $query->where('source_type', 'movement_statement')->orWhere('on_movement_site', true);
                foreach (array_chunk($publishers, 500) as $chunk) {
                    $query->orWhereIn('publisher', $chunk);
                }
                foreach ($known as $domain) {
                    // The first name of the website ("ipob" of ipob.org): in an address on it, or naming it, however written.
                    $query->orWhere('url', 'like', '%'.explode('.', $domain)[0].'%');
                }
            })
            ->distinct()->pluck('article_id')->all();

        $domains = [];
        $pages = [];
        foreach (array_chunk($articleIds, 500) as $chunk) {
            foreach (ArticleSource::query()->whereIn('article_id', $chunk)->get()->groupBy('article_id') as $story) {
                $storyDomains = ArticleSource::movementDomainsIn($story);
                array_push($domains, ...$storyDomains);
                foreach ($story as $source) {
                    if (filled($source->url) && $source->unlinkedOnItsOwn($storyDomains)) {
                        foreach (ReaderText::pagesOf((string) $source->url) as $page) {
                            $pages[$page] = true;
                        }
                    }
                }
            }
        }

        return ['domains' => array_values(array_unique($domains)), 'pages' => $pages];
    }
}
