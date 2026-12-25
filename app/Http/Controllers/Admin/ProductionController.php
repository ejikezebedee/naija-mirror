<?php

namespace App\Http\Controllers\Admin;

use App\Models\OrderArtwork;
use App\Models\Product;
use App\Models\ProductionJob;
use App\Models\ProductMaking;
use App\Models\ProductVariant;
use App\Models\ShopOrder;
use App\Models\Supplier;
use App\Models\SupplierFile;
use App\Services\AuditLogger;
use App\Services\Shop\Suppliers\Production;
use App\Services\Shop\Suppliers\SupplierFiles;
use App\Services\Shop\Suppliers\Supply;
use App\Support\Csv;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** What has to be printed or sewn, the files for it, and whether it came out well. */
final class ProductionController
{
    public function __construct(private readonly Production $production, private readonly AuditLogger $audit) {}

    public function index(Request $request): View
    {
        $this->allow();
        $show = is_string($s = $request->query('show')) && (in_array($s, ['late', 'all', 'repeat'], true) || isset(ProductionJob::STATUSES[$s])) ? $s : 'open';
        $month = ProductionJob::query()->where('checked_at', '>=', now()->startOfMonth())->toBase()->selectRaw('SUM(good) AS good, SUM(bad) AS bad')->first();

        return view('admin.shop.production', [
            'jobs' => ProductionJob::query()->with(['supplier', 'order', 'again.supplierOrder'])->when($show === 'open', fn ($q) => $q->whereIn('status', ProductionJob::OPEN))->when($show === 'late', fn ($q) => $q->late())->when($show === 'repeat', fn ($q) => $q->where('bad', '>', 0))
                ->when(isset(ProductionJob::STATUSES[$show]), fn ($q) => $q->where('status', $show))->orderByRaw('due_on IS NULL')->orderBy('due_on')->orderByDesc('id')->paginate(50)->withQueryString(),
            'show' => $show, 'counts' => ProductionJob::query()->toBase()->groupBy('status')->selectRaw('status, COUNT(*) AS n')->pluck('n', 'status'), 'late' => ProductionJob::query()->late()->count(),
            'month' => ['good' => (int) $month?->good, 'bad' => (int) $month?->bad],
            'costs' => Gate::allows('shop.purchases') ? ProductionJob::query()->whereNotNull('cost_minor')->where('created_at', '>=', now()->startOfMonth())->toBase()->groupBy('currency')->selectRaw('currency, SUM(cost_minor) AS cost')->pluck('cost', 'currency') : collect(),
            'products' => Product::query()->where('type', 'clothing')->whereNull('archived_at')->orderBy('name')->get(), 'suppliers' => Supplier::query()->usable()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function csv(): StreamedResponse
    {
        $this->allow();
        $this->audit->record('shop.production_exported');
        $costs = Gate::allows('shop.purchases');
        $rows = (function () use ($costs) {
            yield ['Job', 'Kind', 'Order', 'Product', 'Size', 'Code', 'Pieces', 'Made by', 'How', 'State', 'Ready by', 'Made (UTC)', 'Checked (UTC)', 'Good', 'Bad', 'Made again for', 'Reason', ...($costs ? ['Cost', 'Currency'] : [])];
            foreach (ProductionJob::query()->with(['supplier', 'order'])->lazyById(500) as $j) {
                yield [$j->number(), ProductionJob::KINDS[$j->kind], $j->order?->number(), $j->name, $j->option, $j->sku, $j->quantity, $j->maker(), $j->method === null ? null : ProductionJob::METHODS[$j->method] ?? $j->method, ProductionJob::STATUSES[$j->status], $j->due_on?->toDateString(),
                    $j->made_at?->format('Y-m-d H:i'), $j->checked_at?->format('Y-m-d H:i'), $j->good, $j->bad, $j->again_of === null ? null : 'J-'.$j->again_of, $j->reason, ...($costs ? [$j->cost_minor === null ? null : Csv::money($j->cost_minor), $j->currency] : [])];
            }
        })();

        return Csv::download('production-'.now()->toDateString().'.csv', $rows);
    }

    /** The jobs of one customer's order. */
    public function start(Request $request, ShopOrder $order): RedirectResponse
    {
        $this->allow();
        Gate::authorize('shop.orders');
        $data = $request->validate(['items' => ['required', 'array'], 'items.*' => ['integer']], ['items.*' => 'Choose what has to be made.']);
        $made = $this->production->start($order, array_values(array_map('intval', $data['items'])), $request->user());

        return redirect()->route('admin.shop.order.supply', $order)->with('message', $made === 0 ? 'All jobs were there already.' : $made.($made === 1 ? ' job' : ' jobs').' written down.');
    }

    /** One piece to look at before anybody sells it. */
    public function sample(Request $request): RedirectResponse
    {
        $this->allow();
        $data = $request->validate(['form' => ['required', 'uuid'], 'item' => ['required', 'string', 'regex:/^\d+\|/'], 'quantity' => ['required', 'integer', 'min:1', 'max:1000'], 'supplier' => ['nullable', 'integer', Rule::exists('suppliers', 'id')->whereNull('archived_at')->whereNull('paused_at')], 'due_on' => ['nullable', 'date_format:Y-m-d'], 'positions' => ['nullable', 'string', 'max:300']],
            ['item.*' => 'Choose a product.', 'quantity.*' => 'Write how many, 1 or more.', 'supplier.*' => 'Choose a supplier you use now.']);
        [$product, $option] = PurchaseController::item($data['item']);
        $job = $this->production->sample(['form' => $data['form'], 'product_id' => $product->id, 'option' => $option, 'name' => $product->name, 'colour' => ProductMaking::query()->where('product_id', $product->id)->value('colour') ?? $product->colour, 'quantity' => (int) $data['quantity'], 'supplier_id' => $data['supplier'] ?? null, 'due_on' => $data['due_on'] ?? null, 'positions' => $data['positions'] ?? null,
            'sku' => ProductVariant::query()->where('product_id', $product->id)->where('option', $option)->value('sku')], $request->user());

        return $this->back($job, 'Written down.');
    }

    public function show(ProductionJob $job): View
    {
        $this->allow();

        return view('admin.shop.production-job', ['job' => $job->load(['order', 'artwork', 'supplier', 'checks.photos', 'checks.user', 'events.user', 'again.supplierOrder', 'supplierOrder'])]);
    }

    public function update(Request $request, ProductionJob $job): RedirectResponse
    {
        $this->allow();
        $data = self::how($request, ['due_on' => ['nullable', 'date_format:Y-m-d'], 'positions' => ['nullable', 'string', 'max:300']]);
        // The page of an approved job sends only the day: what is not sent stays.
        $this->production->change($job, $job->isFixed() ? array_intersect_key($data, $request->all()) : $data, $request->user());

        return $this->back($job, 'Saved.');
    }

    public function step(Request $request, ProductionJob $job, string $step): RedirectResponse
    {
        $this->allow();
        $why = $request->validate(['why' => [$step === 'failed' ? 'required' : 'nullable', 'string', 'max:300']], ['why.required' => 'Write what went wrong.'])['why'] ?? null;
        $this->production->move($job, $step, $why, $request->user());

        return $this->back($job, 'Saved.');
    }

    public function check(Request $request, ProductionJob $job): RedirectResponse
    {
        $this->allow();
        $data = $request->validate(['good' => ['required', 'integer', 'min:0', 'max:1000000'], 'bad' => ['required', 'integer', 'min:0', 'max:1000000'], 'note' => [(int) $request->input('bad') > 0 ? 'required' : 'nullable', 'string', 'max:500'], 'photos' => ['nullable', 'array', 'max:'.SupplierFiles::MOST_PHOTOS], 'photos.*' => ['file', 'max:'.SupplierFiles::MAX_KB]],
            ['good.*' => 'Write whole numbers, 0 is fine.', 'bad.*' => 'Write whole numbers, 0 is fine.', 'note.required' => 'Write what is wrong with the bad ones.', 'photos.max' => 'Add '.SupplierFiles::MOST_PHOTOS.' photos at most.', 'photos.*.*' => 'A photo can have '.(SupplierFiles::MAX_KB / 1024).' MB at most.']);
        $this->production->check($job, (int) $data['good'], (int) $data['bad'], $data['note'] ?? null, array_values($request->file('photos') ?? []), $request->user());

        return $this->back($job, 'Checked.');
    }

    public function again(Request $request, ProductionJob $job): RedirectResponse
    {
        $this->allow();
        $data = $request->validate(['quantity' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:300']], ['quantity.*' => 'Write how many, 1 or more.', 'reason.*' => 'Write why they are made again.']);

        $new = $this->production->again($job, (int) $data['quantity'], $data['reason'], $request->user());

        return $this->back($new, 'Written down. This is the new job.'.($new->supplier_order_id === null ? '' : ' The supplier sees it after somebody approved and sent the supplier order S-'.$new->supplier_order_id.'.'));
    }

    public function cost(Request $request, ProductionJob $job): RedirectResponse
    {
        $this->allow();
        Gate::authorize('shop.purchases');
        $request->merge(['cost' => Money::typed($request->input('cost'), is_string($c = $request->input('currency')) ? $c : '')]);
        $data = $request->validate(['cost' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:100000000'], 'currency' => ['required', Rule::in(array_keys(Money::CURRENCIES))]], ['cost.*' => 'Write the cost like 4.99, or leave it empty.']);
        $this->production->cost($job, isset($data['cost']) ? Money::minor($data['cost']) : null, $data['currency'], $request->user());

        return $this->back($job, 'Saved.');
    }

    /** One page to print and lay beside the machine. */
    public function sheet(ProductionJob $job): View
    {
        $this->allow();

        return view('admin.shop.production-sheet', ['job' => $job->load(['artwork', 'supplier', 'order']), 'files' => 'admin.shop.production.file']);
    }

    /** The picture of a side, or a file for the printer. */
    public function file(ProductionJob $job, string $side, string $type): BinaryFileResponse
    {
        $this->allow();

        return self::give($job, $side, $type);
    }

    public static function give(ProductionJob $job, string $side, string $type): BinaryFileResponse
    {
        $artwork = $job->artwork;
        abort_unless($artwork !== null && in_array($side, $artwork->sides(), true), 404);
        // A refunded order is not printed, and a changed file never is.
        abort_unless($type === 'picture' || ($job->order?->isPaid() && $artwork->isIntact()), 404);
        $disk = Storage::disk('local');
        $path = $type === 'picture' ? $artwork->picturePath($side) : $artwork->printPath($side, $type);
        abort_unless($disk->exists($path), 404);
        $headers = ['Content-Type' => OrderArtwork::TYPES[$type] ?? 'image/png', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];

        return $type === 'picture' ? response()->file($disk->path($path), $headers)
            : response()->download($disk->path($path), (string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $job->number().'-'.($job->sku ?? 'design').'-'.$side.'.'.$type), $headers);
    }

    public function photo(ProductionJob $job, int $file): BinaryFileResponse
    {
        $this->allow();

        return SupplierRecordController::give(SupplierFile::query()->whereIn('check_id', $job->checks()->select('id'))->findOrFail($file), false);
    }

    /** What every new job of a product starts with. */
    public function making(Product $product): View
    {
        $this->allow();
        abort_unless($product->isPosted(), 404);

        return view('admin.shop.making', ['product' => $product, 'making' => ProductMaking::query()->firstOrNew(['product_id' => $product->id])]);
    }

    public function saveMaking(Request $request, Product $product): RedirectResponse
    {
        $this->allow();
        abort_unless($product->isPosted(), 404);
        ProductMaking::query()->updateOrCreate(['product_id' => $product->id], self::how($request));
        $this->audit->record('shop.making_changed', $product);

        return redirect()->route('admin.shop.making', $product)->with('message', 'Saved. New jobs start with this.');
    }

    /**
     * @param  array<string, mixed>  $more
     * @return array<string, mixed>
     */
    private static function how(Request $request, array $more = []): array
    {
        $rules = $more + ['method' => ['nullable', Rule::in(array_keys(ProductionJob::METHODS))], 'blank' => ['nullable', 'string', 'max:160'], 'colour' => ['nullable', 'string', 'max:60'], 'neck_label' => ['nullable', 'string', 'max:160'], 'packaging' => ['nullable', 'string', 'max:160'], 'note' => ['nullable', 'string', 'max:1000']];

        return $request->validate($rules) + array_fill_keys(array_keys($rules), null);
    }

    private function allow(): void
    {
        abort_unless(Supply::isOn(), 404);
        Gate::authorize('shop.production');
    }

    private function back(ProductionJob $job, string $message): RedirectResponse
    {
        return redirect()->route('admin.shop.production.show', $job)->with('message', $message);
    }
}
