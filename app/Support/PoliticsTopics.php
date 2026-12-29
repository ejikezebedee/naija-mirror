<?php

namespace App\Support;

use App\Models\Article;
use App\Models\Category;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Which politics sub-sections (/politics/{slug}: Nigeria, Elections, Governance, ...) the site links to (Search Console,
 * 2026-12-17: 63 pages "Excluded by noindex", most of them empty politics sub-sections linked from every page).
 *
 * The one rule, used by the header's second row and the /sections page (App\Support\Navigation), the topic bar on the
 * politics pages (listing.blade.php) and the hub pages' links (App\Support\Hubs::link): a politics sub-section is
 * linked only when it has at least one story readers can see (Article::visible()). Every other section is linked as
 * before. The sub-section pages themselves stay reachable (noindex while empty, as every thin listing); only the links
 * to them wait for their first story. The Political database (/politics/data) is not a sub-section and is not affected.
 */
final class PoliticsTopics
{
    /** The attribute withFlag() adds: true when the section has at least one visible story. */
    public const FLAG = 'has_visible_stories';

    /**
     * Adds FLAG to every category the query loads, in the same query (one EXISTS sub-select per row), so a list of
     * sections can be filtered without one query per section. Takes a query or a relation (an eager-load constraint
     * on `children`) and returns it.
     *
     * @template TQuery of Builder<Category>|HasMany<Category, Category>
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function withFlag(Builder|HasMany $query): Builder|HasMany
    {
        $query->withExists(['articles as '.self::FLAG => self::visibleOnly(...)]);

        return $query;
    }

    /**
     * The withFlag() constraint: only stories readers can see.
     *
     * @param  Builder<Article>  $query
     * @return Builder<Article>
     */
    private static function visibleOnly(Builder $query): Builder
    {
        return $query->visible();
    }

    /**
     * Whether a link to this section may be shown: any section that is not a politics sub-section, or a politics
     * sub-section with at least one visible story. Uses FLAG when the category was loaded withFlag(), else asks the
     * database once. The category's parent must be loaded (or loadable) to know whether it is a politics sub-section.
     * Transfer Mirror waits for its first story too, and for its switch.
     */
    public static function linkable(Category $category): bool
    {
        if (! $category->isPoliticsTopic()) {
            return ! TransferMirror::covers($category) || TransferMirror::open();
        }
        $flag = $category->getAttribute(self::FLAG);
        if ($flag !== null) {
            return (bool) $flag;
        }

        return Article::query()->visible()->where('category_id', $category->id)->exists();
    }

    /**
     * The categories a list may link to (linkable), in their order.
     *
     * @param  iterable<Category>  $categories
     * @return list<Category>
     */
    public static function linkableOnly(iterable $categories): array
    {
        $kept = [];
        foreach ($categories as $category) {
            if (self::linkable($category)) {
                $kept[] = $category;
            }
        }

        return $kept;
    }
}
