<?php

namespace App\Services\Shop;

use App\Enums\ProductType;
use App\Models\Product;
use App\Models\ProductCollection;
use App\Models\ProductReview;
use App\Models\ProductVariant;
use App\Models\ShopDiscount;
use App\Support\Money;
use App\Support\Shop;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * What a visitor asks of the shop: words, filters and an order, all from the address, so a result can be shared. The
 * shop is small enough to look through in memory, which needs no search service that could fail. A choice the shown
 * products do not offer is left out rather than refused: an old link still opens the shop. Prices are the owner's own in
 * the asked currency; a product without one there is not guessed at.
 */
final class ShopFinder
{
    public const SORTS = ['new' => 'Newest first', 'price' => 'Lowest price first', 'price-down' => 'Highest price first', 'name' => 'Name, A to Z'];

    private const MOST_WORDS = 8;

    /** How much of a long description is looked through. */
    private const TEXT_READ = 1500;

    /** @var array<string, string> what was asked and can be answered, by name in the address */
    public readonly array $asked;

    /** @var array<string, array<string, string>> the choices to offer: filter, then value and label */
    public readonly array $choices;

    /** @var Collection<int, Product> */
    public readonly Collection $found;

    /** @var array<int, array{average: float, count: int}> stars of the shown products, by id */
    public readonly array $stars;

    /** @var array<int, list<ShopDiscount>> running offers of the shown products, by id */
    public readonly array $offers;

    private bool $guess = false;

    /**
     * @param  Collection<int, Product>  $products  everything on show, in the shop's own order
     * @param  array<mixed>  $query
     * @param  list<string>  $currencies  the ones the owner priced something in
     */
    public function __construct(private readonly Collection $products, array $query, array $currencies)
    {
        $this->stars = ProductReview::averages();
        $this->offers = Offers::of($products);
        $this->choices = $this->offered($currencies);
        $this->asked = $this->understood($query);
        $this->found = $this->sorted($this->filtered($this->searched()))->values();
    }

    /** Whether the page shows anything but the whole shop. */
    public function isNarrowed(): bool
    {
        return $this->asked !== [];
    }

    /** Whether a word was found only as a slip of the finger. */
    public function isGuess(): bool
    {
        return $this->guess;
    }

    /** Whether choosing something here could shorten the list. */
    public function offers(string $filter): bool
    {
        $has = fn (Product $p): bool => (bool) match ($filter) {
            'collection' => $p->collection_id,
            'size' => $p->options,
            'colour' => $p->colour,
            'offer' => isset($this->offers[$p->id]),
            // These two are only there when they can leave something out.
            'stars', 'to' => false,
            default => $p->specs[$filter] ?? null,
        };

        return isset($this->asked[$filter]) || count($this->choices[$filter]) > 1 || ($this->choices[$filter] !== [] && ! $this->products->every($has));
    }

    /**
     * @param  list<string>  $currencies
     * @return array<string, array<string, string>>
     */
    private function offered(array $currencies): array
    {
        $by = fn (callable $value): array => $this->products->map($value)->filter()->unique(fn (string $v) => Str::slug($v))->sort(SORT_NATURAL | SORT_FLAG_CASE)
            ->mapWithKeys(fn (string $v) => [Str::slug($v) => $v])->forget('')->all();
        $sizes = $this->products->flatMap(fn (Product $p) => array_keys($p->options ?? []))->map(fn (int|string $s) => (string) $s)->unique()->values();

        return [
            'type' => collect(ProductType::cases())->mapWithKeys(fn (ProductType $t) => [$t->value => $t->label()])->all(),
            'collection' => Product::hasCatalogue() ? ProductCollection::query()->whereKey($this->products->pluck('collection_id')->filter()->unique()->all())->orderBy('name')->pluck('name', 'slug')->all() : [],
            'size' => array_combine($sizes->all(), $sizes->all()),
            'colour' => $by(fn (Product $p) => $p->colour),
            'brand' => $by(fn (Product $p) => $p->specs['brand'] ?? null),
            'for' => $by(fn (Product $p) => $p->specs['for'] ?? null),
            'material' => $by(fn (Product $p) => $p->specs['material'] ?? null),
            'stars' => $this->stars === [] ? [] : ['4' => '4 stars or more', '3' => '3 stars or more'],
            'offer' => $this->offers === [] ? [] : ['1' => 'Only what is on offer'],
            'to' => $this->far(),
            'in' => array_map(fn (string $c) => Money::CURRENCIES[$c], array_combine($currencies, $currencies)),
            'sort' => self::SORTS,
        ];
    }

    /**
     * Every country, when there are some the shop sends nothing to: only what is downloaded can be bought there.
     *
     * @return array<string, string>
     */
    private function far(): array
    {
        $posted = $this->products->filter(fn (Product $p) => $p->isPosted())->count();
        if ($posted === 0 || ! Shop::enabled()) {
            return [];
        }
        $all = Shop::allCountries();

        return count(Shop::countries()) < count($all) ? $all : [];
    }

    /**
     * @param  array<mixed>  $query
     * @return array<string, string>
     */
    private function understood(array $query): array
    {
        $text = fn (string $key): string => is_string($query[$key] ?? null) ? trim(mb_substr(mb_scrub($query[$key]), 0, 100)) : '';
        $asked = ['q' => $text('q')];
        foreach ($this->choices as $filter => $values) {
            $asked[$filter] = isset($values[$text($filter)]) ? $text($filter) : '';
        }
        foreach (['min', 'max'] as $end) {
            $price = Money::typed($text($end), $asked['in']);
            $asked[$end] = $asked['in'] !== '' && is_string($price) && preg_match('/^\d{1,9}(\.\d{1,2})?$/', $price) ? $price : '';
        }
        if ($asked['min'] !== '' && $asked['max'] !== '' && Money::minor($asked['min']) > Money::minor($asked['max'])) {
            [$asked['min'], $asked['max']] = [$asked['max'], $asked['min']];
        }
        $asked['available'] = $text('available') === '1' ? '1' : '';
        // A currency on its own asks nothing; an order by price always has one, and the page then says which.
        if (str_starts_with($asked['sort'], 'price')) {
            $asked['in'] = $asked['in'] !== '' ? $asked['in'] : (string) array_key_first($this->choices['in']);
        } elseif ($asked['min'] === '' && $asked['max'] === '') {
            $asked['in'] = '';
        }

        return array_filter($asked, fn (string $value) => $value !== '');
    }

    /** @return Collection<int, Product> best match first, equal ones in the shop's own order */
    private function searched(): Collection
    {
        if (! isset($this->asked['q'])) {
            return $this->products;
        }
        $words = array_slice(array_values(array_filter(array_unique(preg_split('/\s+/u', $this->asked['q']) ?: []), fn (string $w) => $this->plain($w) !== '')), 0, self::MOST_WORDS);
        if ($words === []) {
            return $this->products->take(0);
        }
        $collections = $this->choices['collection'] === [] ? collect() : ProductCollection::query()->pluck('name', 'id');
        $codes = Stock::ready() ? ProductVariant::query()->where('active', true)->whereNotNull('sku')->whereIn('product_id', $this->products->pluck('id')->all())->get(['product_id', 'sku'])->groupBy('product_id') : collect();
        $index = $this->products->map(fn (Product $p) => $this->index($p, $collections->get($p->collection_id), $codes->get($p->id)?->pluck('sku')->all() ?? []))->all();
        $points = array_fill_keys(array_keys($index), 0);
        foreach ($words as $word) {
            $hits = $this->word($index, $word);
            $points = array_intersect_key($points, $hits);
            foreach ($points as $key => $so) {
                $points[$key] = $so + $hits[$key];
            }
        }
        arsort($points);

        return collect(array_keys($points))->map(fn (int $key) => $this->products[$key]);
    }

    /**
     * As it was typed first ("tnm-003", "t-shirt"), then as separate words ("emerald-green"), and only when nobody uses it
     * as a slip of the finger. A code or a number is never guessed.
     *
     * @param  array<int, array<string, int>>  $index
     * @return array<int, int>
     */
    private function word(array $index, string $typed): array
    {
        $word = $this->plain($typed);
        $one = strlen($word) >= 4 && str_ends_with($word, 's') ? substr($word, 0, -1) : $word;
        $hits = $this->hits($index, fn (string $have) => str_starts_with($have, $word) || $have === $one);
        $same = array_map(fn (string $means) => $this->hits($index, fn (string $have) => str_starts_with($have, $means)), SearchWords::meaning($word));
        foreach ($same === [] ? [] : array_intersect_key(...$same) as $key => $points) {
            $hits[$key] = max($points, $hits[$key] ?? 0);
        }
        if ($hits !== []) {
            return $hits;
        }
        $parts = array_values(array_filter(preg_split('/[^\pL\pN\pM]+/u', $typed) ?: [], fn (string $p) => $this->plain($p) !== ''));
        if (count($parts) > 1) {
            $each = array_map(fn (string $part) => $this->word($index, $part), array_slice($parts, 0, self::MOST_WORDS));

            return array_intersect_key(...$each);
        }
        if (strlen($word) < 4 || preg_match('/\d/', $word)) {
            return [];
        }
        $slips = strlen($word) >= 8 ? 2 : 1;
        $this->guess = true;

        return $this->hits($index, fn (string $have) => abs(strlen($have) - strlen($word)) <= $slips && levenshtein($have, $word) <= $slips);
    }

    /**
     * @param  array<int, array<string, int>>  $index
     * @param  callable(string): bool  $fits
     * @return array<int, int> by product: the points of the best place the word stands in
     */
    private function hits(array $index, callable $fits): array
    {
        $hits = [];
        foreach ($index as $key => $have) {
            foreach ($have as $word => $points) {
                if ($points > ($hits[$key] ?? 0) && $fits((string) $word)) {
                    $hits[$key] = $points;
                }
            }
        }

        return $hits;
    }

    /**
     * @param  list<string>  $codes  of its sizes
     * @return array<string, int> every word a product can be found by, with its points
     */
    private function index(Product $product, ?string $collection, array $codes): array
    {
        $places = [
            [9, [$product->name, $product->sku, $product->barcode, ...$codes]],
            [5, [$collection, $product->colour, ...($product->tags ?? [])]],
            [4, [$product->type->label(), $product->specs['material'] ?? null, $product->specs['brand'] ?? null, $product->specs['for'] ?? null]],
            [1, [$product->summary, mb_substr((string) $product->description, 0, self::TEXT_READ), $product->details]],
        ];
        $have = [];
        foreach ($places as [$points, $texts]) {
            foreach (preg_split('/\s+/u', implode(' ', array_filter($texts))) ?: [] as $word) {
                // "T-shirt" is found as "tshirt", "t" and "shirt"; "TNM-003" as "tnm003" too.
                foreach ([$word, ...(preg_split('/[^\pL\pN\pM]+/u', $word) ?: [])] as $part) {
                    $part = $this->plain($part);
                    if ($part !== '') {
                        $have[$part] ??= $points;
                    }
                }
            }
        }

        return $have;
    }

    private function plain(string $word): string
    {
        return SearchWords::plain($word);
    }

    /**
     * @param  Collection<int, Product>  $products
     * @return Collection<int, Product>
     */
    private function filtered(Collection $products): Collection
    {
        $a = $this->asked + array_fill_keys(['type', 'collection', 'size', 'colour', 'brand', 'for', 'material', 'stars', 'offer', 'to', 'in', 'min', 'max', 'available'], null);
        $there = $a['to'] === null || isset(Shop::countries()[$a['to']]);
        $collection = $a['collection'] === null ? null : ProductCollection::query()->where('slug', $a['collection'])->value('id');

        return $products->filter(function (Product $p) use ($a, $collection, $there): bool {
            $price = $a['in'] === null ? null : $p->priceIn($a['in']);

            return ($a['type'] === null || $p->type->value === $a['type'])
                && ($a['collection'] === null || $p->collection_id === $collection)
                && ($a['size'] === null || ($p->hasOption($a['size']) && ($p->leftOf($a['size']) !== 0 || $p->comesLater($a['size']))))
                && ($a['colour'] === null || Str::slug((string) $p->colour) === $a['colour'])
                && ($a['brand'] === null || Str::slug($p->specs['brand'] ?? '') === $a['brand'])
                && ($a['for'] === null || Str::slug($p->specs['for'] ?? '') === $a['for'])
                && ($a['material'] === null || Str::slug($p->specs['material'] ?? '') === $a['material'])
                && ($a['stars'] === null || ($this->stars[$p->id]['average'] ?? 0) >= (int) $a['stars'])
                && ($a['offer'] === null || isset($this->offers[$p->id]))
                && ($there || ! $p->isPosted())
                && ($a['min'] === null || ($price !== null && $price >= Money::minor($a['min'])))
                && ($a['max'] === null || ($price !== null && $price <= Money::minor($a['max'])))
                && ($a['available'] === null || in_array($p->stateShown(), [Product::ON_SITE, Product::ELSEWHERE], true));
        });
    }

    /**
     * @param  Collection<int, Product>  $products
     * @return Collection<int, Product>
     */
    private function sorted(Collection $products): Collection
    {
        $currency = $this->asked['in'] ?? array_key_first($this->choices['in']);
        $price = fn (Product $p): ?int => $currency === null ? null : $p->priceIn($currency);

        return match ($this->asked['sort'] ?? null) {
            'new' => $products->sortByDesc('id'),
            'name' => $products->sortBy(fn (Product $p) => Str::ascii(mb_strtolower($p->name)), SORT_NATURAL),
            // Without a price in this currency it stands last, whichever way round.
            'price' => $products->sortBy(fn (Product $p) => $price($p) ?? PHP_INT_MAX),
            'price-down' => $products->sortByDesc(fn (Product $p) => $price($p) ?? -1),
            default => $products,
        };
    }
}
