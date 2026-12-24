<?php

namespace App\Services\Shop;

use App\Enums\ProductType;
use App\Models\Product;
use App\Models\ProductChange;
use App\Models\ProductCollection;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Adds and changes products from a table (CSV). The code says which product a line is about. An empty cell changes nothing,
 * how many are left is never read, a new product starts hidden, and one line that is not clear stops the whole table.
 */
final class ProductImport
{
    public const MAX_LINES = 500;

    /** In minor units; the same limit as the product form. */
    private const MAX_PRICE = 10_000_000_000;

    /** Heading => the longest text it takes. Prices ("Price USD") and "Sizes" are read apart. */
    private const COLUMNS = ['name' => 160, 'code' => 40, 'kind' => 40, 'colour' => 60, 'collection' => 120, 'summary' => 200, 'description' => 5000];

    public function __construct(private readonly Stock $stock) {}

    /** @return array{added: int, changed: int} */
    public function run(string $text, User $user): array
    {
        $rows = $this->rows($text);

        return DB::transaction(function () use ($rows, $user): array {
            $done = ['added' => 0, 'changed' => 0];
            $errors = $seen = [];
            foreach ($rows as $line => $row) {
                $code = $row['code'] ?? '';
                $problem = $code !== '' && isset($seen[$code]) ? 'this code is in the table twice' : $this->line($row, $user, $done);
                $seen[$code] = true;
                if ($problem !== null) {
                    $errors[] = "Line {$line}".($code === '' ? '' : " ({$code})").": {$problem}.";
                }
            }
            if ($errors !== []) {
                throw ValidationException::withMessages(['table' => ['Nothing was changed.', ...array_slice($errors, 0, 20)]]);
            }

            return $done;
        }, 3); // a payment may hold the same products for a moment
    }

    /**
     * @param  array<string, string>  $row
     * @param  array{added: int, changed: int}  $done
     * @return string|null what is wrong with the line
     */
    private function line(array $row, User $user, array &$done): ?string
    {
        $code = $row['code'] ?? '';
        if ($code !== '' && preg_match('/^[A-Z0-9]+(-[A-Z0-9]+)*$/D', $code) !== 1) {
            return 'the code can only have letters, numbers and single dashes, like TNM-001';
        }
        foreach (self::COLUMNS as $column => $longest) {
            if (mb_strlen($row[$column] ?? '') > $longest) {
                return "the {$column} is longer than {$longest} letters";
            }
        }
        $prices = [];
        foreach (array_keys(Money::WORLD) as $currency) {
            $typed = Money::typed($row['price '.mb_strtolower($currency)] ?? '', $currency);
            if ($typed === '') {
                continue;
            }
            if (preg_match('/^\d{1,9}(\.\d{1,2})?$/D', (string) $typed) !== 1) {
                return "the price in {$currency} is not clear. Write it like 39.99";
            }
            $prices[$currency] = Money::minor($typed);
            if ($prices[$currency] > self::MAX_PRICE) {
                return "the price in {$currency} is too high";
            }
        }
        $kind = null;
        if (isset($row['kind'])) {
            $kind = collect(ProductType::cases())->first(fn (ProductType $t) => in_array(mb_strtolower($row['kind']), [$t->value, mb_strtolower($t->label())], true));
            if ($kind === null) {
                return 'the kind must be one of '.collect(ProductType::cases())->map(fn (ProductType $t) => $t->label())->join(', ');
            }
        }

        // Our own download also lists products without a code and archived ones: they are known, but not changed here.
        $before = $code !== '' ? Product::query()->where('sku', $code)->lockForUpdate()->first()
            : Product::query()->whereNull('sku')->where('slug', basename($row['address'] ?? ''))->lockForUpdate()->first();
        if ($code === '' && $before === null) {
            return 'it has no code';
        }
        $product = $before === null ? new Product(['sku' => $code, 'published' => false, 'currency' => 'USD', 'position' => 0]) : clone $before;
        if ($before === null) {
            if (! isset($row['name']) || $kind === null) {
                return 'a new product needs a name and a kind';
            }
            $sizes = array_values(array_filter(array_map(trim(...), explode(',', $row['sizes'] ?? '')), fn (string $size) => $size !== ''));
            if (count($sizes) > 30 || preg_grep('/^[^:;\/|]{1,40}$/u', $sizes, PREG_GREP_INVERT) !== []) {
                return 'the sizes are not clear. Write only their names with commas between them, like S, M, L';
            }
            // Nobody has counted anything yet, so nothing is left until the owner says so.
            $product->fill(['options' => $sizes === [] ? null : array_fill_keys($sizes, 0), 'stock' => $sizes === [] && $kind === ProductType::Clothing ? 0 : null, 'design_preview' => $kind === ProductType::Clothing]);
            $product->slug = Product::freeSlug($row['name']);
        }
        if ($before !== null && $kind !== null && $kind !== $before->type) {
            return 'the kind of a product cannot be changed here. Do it on its page';
        }
        foreach (['name', 'colour'] as $column) {
            $old = (string) $before?->getAttribute($column);
            if (str_contains($row[$column] ?? '', '?') && ! str_contains($old, '?') && preg_match('/[^\x00-\x7F]/', $old) === 1) {
                return "the {$column} lost its special letters. Save the table as “CSV UTF-8”";
            }
        }
        $prices += $product->prices();
        if (in_array(0, $prices, true) && max($prices) > 0) {
            return 'a price of 0 means free, so it cannot stand beside a real price';
        }
        $prices = array_replace(array_intersect_key(array_fill_keys(array_keys(Money::WORLD), 0), $prices), $prices);
        $values = array_filter(['name' => $row['name'] ?? null, 'type' => $kind, 'colour' => $row['colour'] ?? null, 'summary' => $row['summary'] ?? null, 'description' => $row['description'] ?? null], fn ($value) => $value !== null);
        if ($prices !== [] && $prices !== $product->prices()) {
            $values += ['price_minor' => reset($prices), 'currency' => array_key_first($prices), 'other_prices' => array_slice($prices, 1) ?: null];
        }
        if (isset($row['collection'])) {
            $collection = $this->collection($row['collection'], $product->collection_id);
            if ($collection === null) {
                return 'more than one collection has this name. Give them different names first';
            }
            $values['collection_id'] = $collection->id;
        }
        $product->fill($values);
        if ($before !== null && ! $product->isDirty()) {
            return null;
        }
        if ($before?->archived_at !== null) {
            return 'this product is archived. Bring it back first';
        }
        if ($code === '') {
            return 'this product has no code yet. Give it one on its page first';
        }
        $product->save(); // writes only what is different, so never the numbers left
        if ($before === null) {
            $this->stock->record($product, 'owner', null, $user);
            $done['added']++;
        } else {
            ProductChange::remember($before, $product, $user);
            $done['changed']++;
        }

        return null;
    }

    /** @return ProductCollection|null null when several have this name and none is the product's own */
    private function collection(string $name, ?int $own): ?ProductCollection
    {
        // Compared here and not by the database, which would take "Oyo" for "Ọ̀yọ́".
        $named = ProductCollection::query()->get()->filter(fn (ProductCollection $c) => mb_strtolower($c->name) === mb_strtolower($name));
        if ($named->isNotEmpty()) {
            return $named->firstWhere('id', $own) ?? ($named->count() === 1 ? $named->first() : null);
        }

        return ProductCollection::query()->create(['name' => $name, 'slug' => ProductCollection::freeSlug($name)]);
    }

    /** @return array<int, array<string, string>> by line number, only the cells that say something */
    private function rows(string $text): array
    {
        $text = (string) preg_replace('/^\xEF\xBB\xBF/', '', $text);
        if (! mb_check_encoding($text, 'UTF-8')) {
            throw ValidationException::withMessages(['table' => 'Some letters would be lost. In Excel choose Save as, then “CSV UTF-8”.']);
        }
        if (substr_count($text, '"') % 2 !== 0) {
            throw ValidationException::withMessages(['table' => 'A quote (") in the table is opened and never closed. Nothing was changed.']);
        }
        $file = fopen('php://temp', 'r+');
        fwrite($file, $text);
        rewind($file);
        $first = (string) strtok($text, "\r\n");
        $separator = collect([',', ';', "\t"])->sortByDesc(fn (string $s) => substr_count($first, $s))->first();
        $read = fn (): array|false => fgetcsv($file, null, $separator, '"', '');
        $headings = array_map(fn (?string $h) => mb_strtolower(trim((string) $h)), $read() ?: []);
        if (! in_array('code', $headings, true) || count(array_filter($headings)) !== count(array_unique(array_filter($headings)))) {
            throw ValidationException::withMessages(['table' => 'The first line must name each column once, and one of them must be “Code”. Download the products to see how a table looks.']);
        }
        $rows = [];
        for ($line = 2; ($cells = $read()) !== false; $line++) {
            if (trim(implode('', $cells)) === '') {
                continue;
            }
            // One cell too many or too few moves the others: "39,99" would become 39.
            if (count($cells) !== count($headings)) {
                throw ValidationException::withMessages(['table' => "Line {$line} has ".count($cells).' columns, but the first line names '.count($headings).'. Put a price with a comma in quotes, like "39,99". Nothing was changed.']);
            }
            $row = [];
            foreach ($cells as $at => $cell) {
                if ($headings[$at] !== 'description' && preg_match('/[\x00-\x08\x0A-\x1F]/', trim((string) $cell)) === 1) {
                    throw ValidationException::withMessages(['table' => "Line {$line} has a line break inside a cell. Only the description may have one. Nothing was changed."]);
                }
                // Our own download puts a quote before a cell that looks like a formula.
                $cell = trim((string) preg_replace("/^'(?=[=+@\\-])/", '', trim(str_replace("\r\n", "\n", (string) $cell))));
                if ($cell !== '' && $headings[$at] !== '') {
                    $row[$headings[$at]] = $headings[$at] === 'code' ? mb_strtoupper($cell) : $cell;
                }
            }
            if ($row !== []) {
                $rows[$line] = $row;
            }
            if (count($rows) > self::MAX_LINES) {
                throw ValidationException::withMessages(['table' => 'That is more than '.self::MAX_LINES.' products. Split the table.']);
            }
        }
        if ($rows === []) {
            throw ValidationException::withMessages(['table' => 'The table has no products in it.']);
        }

        return $rows;
    }
}
