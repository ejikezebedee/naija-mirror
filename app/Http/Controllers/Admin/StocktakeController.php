<?php

namespace App\Http\Controllers\Admin;

use App\Models\ProductVariant;
use App\Models\StockPlace;
use App\Models\Stocktake;
use App\Services\AuditLogger;
use App\Services\Shop\Stock;
use App\Services\Shop\StockBook;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Counting what is really on the shelves. */
final class StocktakeController
{
    /** Sizes on one page. */
    private const PER_PAGE = 200;

    public function __construct(private readonly StockBook $book, private readonly AuditLogger $audit) {}

    public function index(): View
    {
        $this->allow();

        return view('admin.shop.counts', ['counts' => Stocktake::query()->withCount('lines')->orderByDesc('id')->paginate(30), 'places' => StockPlace::query()->used()->get()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->allow();
        $place = StockController::place($request->validate(['place' => ['nullable', 'integer', Rule::exists('stock_places', 'id')->whereNull('closed_at')]])['place'] ?? null);
        $open = Stocktake::query()->whereNull('closed_at')->where('place_id', $place)->first();
        if ($open !== null) {
            return redirect()->route('admin.shop.counts.show', $open)->with('message', 'This count was started already. Carry on here.');
        }
        $count = Stocktake::query()->create(['place_id' => $place, 'place_name' => $place === null ? 'Main place' : StockPlace::query()->whereKey($place)->value('name'), 'user_id' => $request->user()->id]);
        $this->audit->record('shop.count_started', $count, ['place' => $count->place_name]);

        return redirect()->route('admin.shop.counts.show', $count);
    }

    public function show(Stocktake $count): View
    {
        $this->allow();

        $lines = $count->lines()->get()->keyBy(fn ($l) => $l->product_id.'|'.$l->option);
        $rows = collect($this->book->rows())->filter(fn (array $r) => $r['left'] !== null && ($count->closed_at === null || $lines->has($r['product']->id.'|'.$r['option'])))->values();
        // In pages: a server takes only so many fields of one form.
        $page = Paginator::resolveCurrentPage();

        return view('admin.shop.count', ['count' => $count, 'lines' => $lines,
            'rows' => new LengthAwarePaginator($rows->forPage($page, self::PER_PAGE)->values(), $rows->count(), self::PER_PAGE, $page, ['path' => route('admin.shop.counts.show', $count)])]);
    }

    public function save(Request $request, Stocktake $count): RedirectResponse
    {
        $this->allow();
        abort_if($count->closed_at !== null, 409);
        $data = $request->validate(['counted' => ['required', 'array', 'max:'.self::PER_PAGE], 'counted.*' => ['nullable', 'integer', 'min:0', 'max:1000000']], ['counted.*.*' => 'Write whole numbers, 0 or more.']);
        $counted = [];
        foreach (ProductVariant::query()->whereKey(array_keys($data['counted']))->get() as $variant) {
            $number = $data['counted'][$variant->id];
            $counted[$variant->product_id.'|'.$variant->option] = $number === null ? null : (int) $number;
        }
        $this->book->count($count, $counted);

        return redirect()->route('admin.shop.counts.show', $request->integer('page') > 1 ? [$count, 'page' => $request->integer('page')] : $count)->with('message', 'Saved. Nothing in the stock has changed yet.');
    }

    public function close(Request $request, Stocktake $count): RedirectResponse
    {
        $this->allow();
        $changed = $this->book->finish($count, $request->user());
        $this->audit->record('shop.count_finished', $count, ['changed' => $changed]);

        return redirect()->route('admin.shop.counts')->with('message', $changed === 0 ? 'Finished. Nothing had to change.' : ($changed === 1 ? 'Finished. 1 number was corrected.' : "Finished. {$changed} numbers were corrected."));
    }

    public function destroy(Stocktake $count): RedirectResponse
    {
        $this->allow();
        abort_if($count->closed_at !== null, 409);
        $count->delete();
        $this->audit->record('shop.count_dropped', null, ['place' => $count->place_name]);

        return redirect()->route('admin.shop.counts')->with('message', 'Dropped. The stock is as it was.');
    }

    private function allow(): void
    {
        abort_unless(Stock::hasBook(), 404);
        Gate::authorize('shop.stock');
    }
}
