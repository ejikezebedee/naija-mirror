<?php

namespace App\Http\Controllers\Admin;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockLevel;
use App\Models\StockMovement;
use App\Models\StockPlace;
use App\Models\Stocktake;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use App\Services\Shop\BackInStock;
use App\Services\Shop\Stock;
use App\Services\Shop\StockBook;
use App\Support\Barcode;
use App\Support\Csv;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** What is in stock, where it lies, and what happened to it. */
final class StockController
{
    public function __construct(private readonly StockBook $book, private readonly AuditLogger $audit) {}

    public function index(Request $request): View|RedirectResponse
    {
        $this->maySee();
        $find = is_string($find = $request->query('find')) ? mb_substr(trim($find), 0, 100) : '';
        $rows = $this->book->rows();
        $lots = collect();
        if ($find !== '') {
            // A scanner types the code and presses Enter: straight to that size.
            $exact = array_values(array_filter($rows, fn (array $r) => in_array(mb_strtolower($find), [mb_strtolower((string) $r['variant']->sku), $r['variant']->barcode, count($r['product']->options ?? []) < 2 ? $r['product']->barcode : null], true)
                || ($r['variant']->barcode !== null && $r['variant']->barcode === Barcode::typed($find))));
            if (count($exact) === 1) {
                return redirect()->route('admin.shop.stock.product', [$exact[0]['product'], 'size' => $exact[0]['option'] === '' ? null : $exact[0]['option']]);
            }
            $lots = StockMovement::query()->with('product')->where('lot', $find)->orderByDesc('id')->limit(50)->get();
            $words = mb_strtolower($find);
            $rows = array_values(array_filter($rows, fn (array $r) => str_contains(mb_strtolower($r['product']->name.' '.$r['option'].' '.$r['variant']->sku.' '.$r['product']->sku.' '.$r['product']->barcode.' '.$r['variant']->shelf), $words)));
        }

        return view('admin.shop.stock', [
            'rows' => $rows, 'find' => $find, 'lots' => $lots, 'wanted' => BackInStock::waiting(),
            'places' => StockPlace::query()->used()->withSum('levels', 'quantity')->get(),
            'suggestions' => $find === '' ? $this->book->suggestions() : [],
            'value' => $find === '' && Gate::allows('shop.purchases') ? $this->book->value() : null,
            'corrected' => StockMovement::query()->with('product')->where('reason', 'correction')->where('created_at', '>', now()->subDays(StockBook::DAYS))->orderByDesc('id')->limit(20)->get(),
        ]);
    }

    public function show(Product $product, Request $request): View
    {
        $this->maySee();
        abort_unless($product->isPosted(), 404);

        return view('admin.shop.stock-product', [
            'product' => $product, 'rows' => $this->book->rows([$product->id]), 'wanted' => BackInStock::waiting()[$product->id] ?? [],
            'places' => StockPlace::query()->used()->get(),
            'size' => is_string($size = $request->query('size')) ? $size : null,
            'movements' => $product->movements()->with(['user', 'order'])->paginate(50),
            'names' => StockPlace::query()->pluck('name', 'id'),
        ]);
    }

    public function change(Request $request, Product $product): RedirectResponse
    {
        $this->mayChange();
        abort_unless($product->isPosted() && $product->archived_at === null, 404);
        $data = $request->validate([
            'option' => ['nullable', 'string', 'max:40'],
            'kind' => ['required', Rule::in(array_keys(StockBook::KINDS))],
            'quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'place' => ['nullable', 'integer', Rule::exists('stock_places', 'id')->whereNull('closed_at')],
            'to_place' => ['nullable', 'integer', Rule::exists('stock_places', 'id')->whereNull('closed_at')],
            'note' => ['nullable', 'string', 'max:300'],
            'form' => ['required', 'uuid'],
        ], ['kind.*' => 'Choose what happened.', 'quantity.*' => 'Write how many, 1 or more.', 'form.*' => 'Open this page again and repeat it.']);
        if ($data['kind'] === 'moved' && ($data['place'] ?? null) == ($data['to_place'] ?? null)) {
            return back()->withInput()->withErrors(['to_place' => 'Choose two different places.']);
        }
        $this->book->change($product, ['option' => (string) ($data['option'] ?? ''), 'kind' => $data['kind'], 'quantity' => (int) $data['quantity'], 'place' => self::place($data['place'] ?? null),
            'to_place' => self::place($data['to_place'] ?? null), 'note' => $data['note'] ?? null, 'form' => $data['form']], $request->user());

        return redirect()->route('admin.shop.stock.product', $product)->with('message', 'Written down.');
    }

    public function settings(Request $request, Product $product, ContentCache $cache): RedirectResponse
    {
        Gate::authorize('shop.manage');
        abort_unless(Stock::hasBook() && $product->isPosted() && $product->archived_at === null, 404);
        $codes = array_map(fn (mixed $code) => Barcode::typed($code), (array) $request->input('barcode', []));
        $request->merge(['barcode' => $codes]);
        // By the number of the size's row: a size's name may hold signs that a form field's name cannot.
        $variants = $product->variants()->where('active', true)->pluck('id')->all();
        $data = $request->validate([
            'low_at' => ['nullable', 'integer', 'min:0', 'max:60000'],
            'shelf' => ['array'], 'shelf.*' => ['nullable', 'string', 'max:60'],
            'barcode' => ['array'],
            'barcode.*' => ['nullable', 'string', function (string $name, mixed $value, \Closure $fail) use ($codes, $product): void {
                if (! Barcode::isRight((string) $value)) {
                    $fail('One number in the barcode is wrong. Copy it again from the label.');
                } elseif ((string) array_search($value, $codes, true) !== substr($name, 8)) {
                    $fail('Two sizes cannot have the same barcode.');
                } elseif (ProductVariant::query()->where('barcode', $value)->where('product_id', '!=', $product->id)->exists()) {
                    $fail('Another product has this barcode already.');
                }
            }],
            'later_kind' => ['nullable', Rule::in(array_keys(Product::LATER))],
            'later_note' => ['nullable', 'required_with:later_kind', 'string', 'max:250'],
            'later_most' => ['nullable', 'required_with:later_kind', 'integer', 'min:1', 'max:60000'],
        ], ['later_note.required_with' => 'Tell buyers when it comes. The site never promises a day by itself.', 'later_most.required_with' => 'Write how many you can sell before they are here.', 'low_at.*' => 'Write a whole number, or leave it empty.']);
        DB::transaction(function () use ($product, $data, $variants): void {
            Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail()->update([
                'low_at' => $data['low_at'] ?? null,
                'later' => isset($data['later_kind']) ? ['kind' => $data['later_kind'], 'note' => trim($data['later_note']), 'most' => (int) $data['later_most']] : null,
            ]);
            // First all empty, so two sizes can change codes with each other.
            ProductVariant::query()->where('product_id', $product->id)->update(['barcode' => null]);
            foreach ($variants as $id) {
                ProductVariant::query()->whereKey($id)->update(['shelf' => $data['shelf'][$id] ?? null, 'barcode' => $data['barcode'][$id] ?? null]);
            }
            $this->audit->record('shop.stock_settings', $product, ['low_at' => $data['low_at'] ?? null, 'later' => $data['later_kind'] ?? null, 'later_most' => $data['later_most'] ?? null]);
        });
        $cache->bump();

        return redirect()->route('admin.shop.stock.product', $product)->with('message', 'Saved.');
    }

    public function shelf(Request $request, StockLevel $level): RedirectResponse
    {
        $this->mayChange();
        $data = $request->validate(['shelf' => ['nullable', 'string', 'max:60']]);
        $level->update($data);

        return redirect()->route('admin.shop.stock.product', $level->product_id)->with('message', 'Saved.');
    }

    public function addPlace(Request $request): RedirectResponse
    {
        $this->mayChange();
        $data = $request->validate(['name' => ['required', 'string', 'max:80', Rule::unique('stock_places', 'name')->whereNull('closed_at')], 'note' => ['nullable', 'string', 'max:300']], ['name.unique' => 'You have a place with this name.']);
        $this->audit->record('shop.stock_place_added', StockPlace::query()->updateOrCreate(['name' => $data['name']], $data + ['closed_at' => null]), ['name' => $data['name']]);

        return redirect()->route('admin.shop.stock')->with('message', 'Added. Move pieces there from a product’s stock page.');
    }

    public function renamePlace(Request $request, StockPlace $place): RedirectResponse
    {
        $this->mayChange();
        $place->update($request->validate(['name' => ['required', 'string', 'max:80', Rule::unique('stock_places', 'name')->ignore($place->id)], 'note' => ['nullable', 'string', 'max:300']], ['name.unique' => 'You have a place with this name.']));

        return redirect()->route('admin.shop.stock')->with('message', 'Saved.');
    }

    public function removePlace(StockPlace $place): RedirectResponse
    {
        $this->mayChange();
        if (Stocktake::query()->where('place_id', $place->id)->whereNull('closed_at')->exists()) {
            return redirect()->route('admin.shop.stock')->withErrors(['place' => 'A count at '.$place->name.' is still open. Finish it or drop it first.']);
        }
        $gone = DB::transaction(function () use ($place): bool {
            StockPlace::query()->whereKey($place->id)->lockForUpdate()->firstOrFail();
            if (StockLevel::query()->where('place_id', $place->id)->where('quantity', '>', 0)->lockForUpdate()->exists()) {
                return false;
            }
            $this->audit->record('shop.stock_place_removed', $place, ['name' => $place->name]);

            return $place->update(['closed_at' => now()]);
        });

        return $gone ? redirect()->route('admin.shop.stock')->with('message', 'Removed.')
            : redirect()->route('admin.shop.stock')->withErrors(['place' => 'There are still pieces at '.$place->name.'. Move them first.']);
    }

    public function csv(): StreamedResponse
    {
        $this->maySee();
        $rows = [['Product', 'Size', 'Code', 'Barcode', 'Here', 'Kept for people paying now', 'Owed to buyers', 'Free to sell', 'On its way', 'Damaged', 'Warn at']];
        foreach ($this->book->rows() as $r) {
            $rows[] = [$r['product']->name, $r['option'], $r['variant']->sku, $r['variant']->barcode, $r['left'] ?? 'no limit', $r['held'], $r['owed'], $r['free'] ?? 'no limit', $r['incoming'], $r['damaged'], $r['product']->low_at];
        }
        $this->audit->record('shop.stock_exported');

        return Csv::download('stock-'.now()->toDateString().'.csv', $rows);
    }

    /** Everything that ever happened to the stock. */
    public function history(): StreamedResponse
    {
        $this->maySee();
        $this->audit->record('shop.stock_history_exported');
        $places = StockPlace::query()->pluck('name', 'id');
        $orders = Gate::allows('shop.orders');
        $rows = (function () use ($places, $orders) {
            yield ['When (UTC)', 'Product', 'Size', 'What happened', 'Before', 'After', 'How many', 'Place', 'To', 'Delivery number', 'Purchase line', 'Order', 'Who', 'Note'];
            foreach (StockMovement::query()->with(['product:id,name', 'user:id,name', 'order:id,uuid'])->lazyById(500) as $m) {
                yield [$m->created_at->format('Y-m-d H:i'), $m->product?->name, $m->option, $m->label(), $m->before, $m->after, $m->quantity, $places[$m->place_id] ?? 'Main place', $m->reason === 'moved' ? $places[$m->to_place_id] ?? 'Main place' : null, $m->lot, $m->purchase_line_id, $orders ? $m->order?->number() : null, $m->user?->name, $m->note];
            }
        })();

        return Csv::download('stock-history-'.now()->toDateString().'.csv', $rows);
    }

    private function maySee(): void
    {
        abort_unless(Stock::hasBook(), 404);
        abort_unless(Gate::any(['shop.stock', 'shop.purchases']), 403);
    }

    private function mayChange(): void
    {
        abort_unless(Stock::hasBook(), 404);
        Gate::authorize('shop.stock');
    }

    public static function place(mixed $id): ?int
    {
        return $id === null || $id === '' ? null : (int) $id;
    }
}
