<?php

namespace App\Services;

use App\Enums\ArticleKind;
use App\Models\Article;
use App\Support\TransferMirror;
use Illuminate\Support\Collection;

/**
 * "Most read" under a story: the front page's own ranking (HomePage::mostRead, real human readings only), as headlines
 * and links. The ranking is the same for every reader and kept with ContentCache, so a story page adds no query for it; a transfer keeps its sign;
 * the numbers are never shown.
 */
class MostReadList
{
    public const SIZE = 5;

    /** Fewer stories than this is not a list: the block is left out (the front page's own minimum). */
    public const MIN = 3;

    public function __construct(private readonly ContentCache $cache) {}

    /**
     * Without the story being read and the stories its page already links to (Related reporting, "Also read"). Paid posts
     * are left out as well: a bare headline cannot carry their "Paid for by" label (as in Seo\RelatedStories). So are
     * stories an editor set to noindex, as in the "Also read" links.
     *
     * @param  Collection<int, Article>  $linked
     * @return list<array{url: string, title: string, sign: ?string}>
     */
    public function for(Article $article, Collection $linked): array
    {
        // Slugs, not addresses: a link built from one request's host must not be kept for other readers.
        $ranking = $this->cache->remember('most-read:v3', fn () => HomePage::mostRead(TransferMirror::ready() ? ['category'] : [], ['id', 'slug', 'title', 'kind', 'indexable', ...(TransferMirror::ready() ? ['football_format', 'transfer_status', 'transfer_deal', 'excerpt', 'category_id'] : [])])
            ->reject(fn (Article $a) => $a->kind === ArticleKind::Sponsored || ! $a->indexable)
            ->map(fn (Article $a) => ['id' => $a->id, 'slug' => $a->slug, 'title' => $a->title, 'sign' => $a->transferSign()])->values()->all(), 300, 1800);

        $skip = $linked->pluck('id')->push($article->id)->all();
        $stories = array_slice(array_values(array_filter($ranking, fn (array $s) => ! in_array($s['id'], $skip, true))), 0, self::SIZE);

        return count($stories) < self::MIN ? []
            : array_map(fn (array $s) => ['url' => route('article', $s['slug']), 'title' => $s['title'], 'sign' => $s['sign']], $stories);
    }
}
