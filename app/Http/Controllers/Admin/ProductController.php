<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ProductType;
use App\Models\Media;
use App\Models\Product;
use App\Models\ShopOrderItem;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use App\Services\Media\ChunkedUpload;
use App\Services\Media\MediaIngestor;
use App\Services\Media\MediaPublisher;
use App\Services\Shop\ProductFiles;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** The shop's products: one page to add, change, show, hide and delete them. */
class ProductController
{
    public function __construct(private readonly AuditLogger $audit, private readonly ContentCache $cache, private readonly ProductFiles $files) {}

    public function index(): View
    {
        Gate::authorize('shop.manage');

        return view('admin.shop.index', ['products' => Product::query()->with('media')->orderBy('position')->orderByDesc('id')->get()]);
    }

    public function create(): View
    {
        Gate::authorize('shop.manage');

        return view('admin.shop.form', ['product' => new Product(['currency' => 'USD', 'published' => true])]);
    }

    public function store(Request $request, MediaIngestor $ingestor): RedirectResponse
    {
        Gate::authorize('shop.manage');

        return $this->save($request, new Product, $ingestor);
    }

    public function edit(Product $product): View
    {
        Gate::authorize('shop.manage');

        return view('admin.shop.form', ['product' => $product->load('media')]);
    }

    public function update(Request $request, Product $product, MediaIngestor $ingestor): RedirectResponse
    {
        Gate::authorize('shop.manage');

        return $this->save($request, $product, $ingestor);
    }

    public function destroy(Product $product): RedirectResponse
    {
        Gate::authorize('shop.manage');
        if (ShopOrderItem::query()->where('product_id', $product->id)->exists()) {
            return redirect()->route('admin.shop.edit', $product)->withErrors(['product' => 'People ordered this, and may still need their download. Untick “Show it in the shop” to stop selling it.']);
        }
        $this->audit->record('shop.product_deleted', $product, ['name' => $product->name]);
        $product->delete();
        $this->files->delete($product->file_path);
        $this->cache->bump();

        return redirect()->route('admin.shop')->with('message', 'Product deleted.');
    }

    /** Receives the file buyers get, in small parts (App\Services\Media\ChunkedUpload). The last part answers with its code. */
    public function file(Request $request, ChunkedUpload $upload): JsonResponse
    {
        Gate::authorize('shop.manage');
        $part = $upload->receive($request, 'shop-uploads', ProductFiles::maxBytes(), (int) config('media.audio_chunk_kb'), 'file',
            'The file is too large: the limit is '.intdiv(ProductFiles::maxBytes(), 1048576).' MB.', 'file');
        if (! $part['complete']) {
            return response()->json(['received' => $part['received'], 'total' => $part['total']]);
        }
        try {
            return response()->json(['token' => $this->files->accept($part['path'], $part['name'], $request->user())]);
        } finally {
            @unlink($part['path']);
        }
    }

    private function save(Request $request, Product $product, MediaIngestor $ingestor): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'type' => ['required', Rule::enum(ProductType::class)],
            'description' => ['nullable', 'string', 'max:5000'],
            'prices' => ['nullable', 'array:'.implode(',', array_keys(Money::WORLD))],
            'prices.*' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:100000000'],
            'buy_url' => ['nullable', 'url:https', 'max:2048'],
            'sizes' => ['nullable', 'string', 'max:1000'],
            'stock' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'sizes_were' => ['nullable', 'string', 'max:1000'],
            'stock_was' => ['nullable', 'integer'],
            'file_token' => ['nullable', 'uuid'],
            'position' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'published' => ['nullable', 'boolean'],
            'picture' => ['nullable', 'file', 'max:'.config('media.max_upload_kb'), 'mimetypes:image/jpeg,image/png,image/webp'],
        ], ['buy_url.url' => 'The checkout link must start with https://']);

        $prices = $this->prices($data['prices'] ?? []);
        $options = $this->sizes((string) ($data['sizes'] ?? ''));
        $were = $this->sizes((string) ($data['sizes_were'] ?? ''));
        $stock = $options === [] && isset($data['stock']) ? (int) $data['stock'] : null;
        $file = isset($data['file_token']) ? $this->files->uploaded($request->user(), $data['file_token']) : null;
        if (isset($data['file_token']) && $file === null) {
            throw ValidationException::withMessages(['file_token' => 'Choose the file for buyers again. The upload was not kept.']);
        }

        $note = '';
        if ($request->hasFile('picture')) {
            $media = $ingestor->ingest($request->file('picture'), $request->user(), [
                'alt' => $data['name'],
                'credit' => (string) config('app.name'),
                'license' => 'Own product picture',
            ]);
            if ($media->status === Media::STAGING && MediaPublisher::singleEditorApproves($request->user()) && $media->canBeApproved()) {
                $media = app(MediaPublisher::class)->approve($media, $request->user());
            }
            $product->media_id = $media->id;
            $note = $media->isPublic() ? '' : ' The picture appears after it is approved in the media library.';
        }

        $isNew = ! $product->exists;
        $values = [
            'name' => trim($data['name']),
            'type' => $data['type'],
            'description' => isset($data['description']) ? trim(str_replace("\r\n", "\n", $data['description'])) : null,
            'price_minor' => $prices === [] ? null : reset($prices),
            'currency' => array_key_first($prices) ?? 'USD',
            'other_prices' => array_slice($prices, 1) ?: null,
            'buy_url' => $data['buy_url'] ?? null,
            'position' => (int) ($data['position'] ?? 0),
            'published' => $request->boolean('published'),
        ] + ($file ?? []);
        if ($isNew) {
            // The address is set once, so links shared by buyers keep working when the name changes.
            $product->slug = $this->freeSlug($values['name']);
        }
        $oldFile = DB::transaction(function () use ($product, $values, $options, $were, $stock, $data): ?string {
            // Something may have been sold since the form was opened: a number the owner did not touch stays as it is now.
            $now = $product->exists ? Product::query()->whereKey($product->id)->lockForUpdate()->first() : null;
            foreach ($options as $size => $left) {
                if (array_key_exists($size, $were) && $were[$size] === $left && $now?->hasOption((string) $size)) {
                    $options[$size] = $now->options[$size];
                }
            }
            if ($now !== null && $options === [] && ! $now->options && (string) ($data['stock'] ?? '') === (string) ($data['stock_was'] ?? '')) {
                $stock = $now->stock;
            }
            $product->fill($values + ['options' => $options ?: null, 'stock' => $stock]);
            // The numbers are always written: this copy of the product may be older than the row.
            $product->save();
            Product::query()->whereKey($product->id)->toBase()->update(['options' => $options === [] ? null : json_encode($options), 'stock' => $stock]);

            return $now?->file_path;
        });
        $this->files->delete($oldFile);
        $this->audit->record($isNew ? 'shop.product_added' : 'shop.product_changed', $product, ['name' => $product->name, 'published' => $product->published]);
        $this->cache->bump();

        return redirect()->route('admin.shop')->with('message', $this->saved($product).$note);
    }

    private function saved(Product $product): string
    {
        if (! $product->published) {
            return 'Saved. It is hidden from the shop.';
        }
        $missing = $product->missing();

        return $missing === [] ? 'Saved. It is on sale now.' : 'Saved. The shop says “Available soon”. Still needed: '.implode(', ', $missing).'.';
    }

    /**
     * The owner's prices exactly as typed: an empty box stays empty.
     *
     * @param  array<string, string|null>  $given
     * @return array<string, int>
     */
    private function prices(array $given): array
    {
        $prices = [];
        foreach (array_keys(Money::WORLD) as $currency) {
            if (($given[$currency] ?? '') !== '') {
                $prices[$currency] = Money::minor($given[$currency]);
            }
        }
        if (in_array(0, $prices, true) && max($prices) > 0) {
            throw ValidationException::withMessages(['prices' => 'A price of 0 means free. Fill in a real price in each box you use, or leave the box empty.']);
        }

        return $prices;
    }

    /**
     * One size on each line, "M" or "M: 10" (how many are left).
     *
     * @return array<string, int|null>
     */
    private function sizes(string $text): array
    {
        $sizes = [];
        foreach (array_filter(array_map('trim', preg_split('/\R/u', $text) ?: []), fn (string $line) => $line !== '') as $line) {
            if (preg_match('/^([^:\x00-\x1F]{1,40}?)\s*(?::\s*(\d{1,6}))?$/u', $line, $m) !== 1) {
                throw ValidationException::withMessages(['sizes' => "“{$line}” is not clear. Write one size on each line, for example “M” or “M: 10”."]);
            }
            $sizes[$m[1]] = isset($m[2]) ? (int) $m[2] : null;
        }

        return array_slice($sizes, 0, 30, true);
    }

    private function freeSlug(string $name): string
    {
        $base = Str::limit(Str::slug($name) ?: 'product', 150, '');
        $slug = $base;
        for ($n = 2; Product::query()->where('slug', $slug)->exists(); $n++) {
            $slug = $base.'-'.$n;
        }

        return $slug;
    }
}
