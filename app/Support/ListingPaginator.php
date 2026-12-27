<?php

namespace App\Support;

use Illuminate\Contracts\Pagination\LengthAwarePaginator as LengthAwarePaginatorContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * Numbered story lists (sections, topics, countries, authors, search, podcast) with one address per page:
 *
 * - page 1 is the plain address (its links never say ?page=1), page N is the address plus ?page=N;
 * - only the parameters a list really uses travel in its page links and canonical (search keeps q); tracking
 *   parameters such as utm_source are dropped, so they never make a second canonical address;
 * - a page number that is not a whole number from 1 to 100,000 (page=abc, page=0, page[]=1) is 404, not a redirect
 *   (an empty ?page= is page 1);
 * - a page past the last one is 404 (an empty first page stays 200 where the list allows it).
 */
final class ListingPaginator extends LengthAwarePaginator
{
    public const MAX_PAGE = 100000;

    /** The requested page number; 404 when it is present but not a whole number from 1 to MAX_PAGE. */
    public static function requestedPage(Request $request): int
    {
        $raw = $request->query->all()['page'] ?? null;
        // Absent or empty (?page=, which ConvertEmptyStringsToNull turns into null) is page 1, as before.
        if ($raw === null || $raw === '') {
            return 1;
        }
        $page = is_string($raw) && preg_match('/^[1-9][0-9]{0,5}$/', $raw) === 1 ? (int) $raw : null;
        abort_if($page === null || $page > self::MAX_PAGE, 404);

        return $page;
    }

    /**
     * The page number an old address carries to the address it forwards to: a valid page 2 or later, else null (page 1
     * or an invalid number is simply dropped, so the forward still lands on a real page).
     */
    public static function pageToForward(Request $request): ?int
    {
        $raw = $request->query->all()['page'] ?? null;
        $page = is_string($raw) && preg_match('/^[1-9][0-9]{0,5}$/', $raw) === 1 ? (int) $raw : null;

        return $page !== null && $page >= 2 && $page <= self::MAX_PAGE ? $page : null;
    }

    /**
     * @param  list<string>  $keep  query parameters carried in page links and canonicals (for example ['q'])
     */
    public static function for(Request $request, Builder $query, int $perPage, array $keep = [], bool $allowEmptyFirstPage = true): LengthAwarePaginatorContract
    {
        $page = self::requestedPage($request);
        $total = (clone $query)->toBase()->getCountForPagination();
        $items = $total > 0 ? $query->forPage($page, $perPage)->get() : $query->getModel()->newCollection();

        $paginator = new self($items, $total, $perPage, $page, ['path' => $request->url(), 'pageName' => 'page']);
        $paginator->appends(array_filter($request->only($keep), fn ($value) => is_string($value) && $value !== ''));
        abort_if($page > 1 && $page > $paginator->lastPage(), 404);
        abort_if(! $allowEmptyFirstPage && $total === 0, 404);

        return $paginator;
    }

    /**
     * A list that is in memory already, in its final order.
     *
     * @template T
     *
     * @param  Collection<int, T>  $all
     * @param  array<string, string>  $query  what the page links carry
     * @return LengthAwarePaginatorContract<int, T>
     */
    public static function of(Request $request, Collection $all, int $perPage, string $path, array $query = []): LengthAwarePaginatorContract
    {
        $page = self::requestedPage($request);
        $paginator = new self($all->forPage($page, $perPage)->values(), $all->count(), $perPage, $page, ['path' => $path, 'pageName' => 'page', 'query' => $query]);
        abort_if($page > 1 && $page > $paginator->lastPage(), 404);

        return $paginator;
    }

    /** Page 1 is the plain address; other pages add only the kept parameters and the page number. */
    public function url($page): string
    {
        if ($page <= 1 && $this->query === []) {
            return $this->path();
        }
        if ($page <= 1) {
            return $this->path().'?'.http_build_query($this->query, '', '&', PHP_QUERY_RFC3986);
        }

        return parent::url($page);
    }
}
