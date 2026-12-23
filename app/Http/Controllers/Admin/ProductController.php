<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ProductType;
use App\Models\Media;
use App\Models\Product;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use App\Services\Media\MediaIngestor;
use App\Services\Media\MediaPublisher;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** The shop's products: one page to add, change, show, hide and delete them. */
class ProductController
{
    public function __construct(private readonly AuditLogger $audit, private readonly ContentCache $cache) {}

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
        $this->audit->record('shop.product_deleted', $product, ['name' => $product->name]);
        $product->delete();
        $this->cache->bump();

        return redirect()->route('admin.shop')->with('message', 'Product deleted.');
    }

    private function save(Request $request, Product $product, MediaIngestor $ingestor): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'type' => ['required', Rule::enum(ProductType::class)],
            'description' => ['nullable', 'string', 'max:5000'],
            'price' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:100000000'],
            'currency' => ['required', Rule::in(array_keys(Product::CURRENCIES))],
            'other' => ['nullable', 'array:'.implode(',', array_keys(Money::WORLD))],
            'other.*' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:100000000'],
            'buy_url' => ['nullable', 'url:https', 'max:2048'],
            'position' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'published' => ['nullable', 'boolean'],
            'picture' => ['nullable', 'file', 'max:'.config('media.max_upload_kb'), 'mimetypes:image/jpeg,image/png,image/webp'],
        ], ['buy_url.url' => 'The checkout link must start with https://']);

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
        $product->fill([
            'name' => trim($data['name']),
            'type' => $data['type'],
            'description' => isset($data['description']) ? trim(str_replace("\r\n", "\n", $data['description'])) : null,
            'price_minor' => isset($data['price']) ? (int) round((float) $data['price'] * 100) : null,
            'currency' => $data['currency'],
            'other_prices' => collect($data['other'] ?? [])->except($data['currency'])->filter(fn ($price) => (float) $price > 0)->map(fn ($price) => Money::minor($price))->all() ?: null,
            'buy_url' => $data['buy_url'] ?? null,
            'position' => (int) ($data['position'] ?? 0),
            'published' => $request->boolean('published'),
        ]);
        if ($isNew) {
            // The address is set once, so links shared by buyers keep working when the name changes.
            $product->slug = $this->freeSlug($product->name);
        }
        $product->save();
        $this->audit->record($isNew ? 'shop.product_added' : 'shop.product_changed', $product, ['name' => $product->name, 'published' => $product->published]);
        $this->cache->bump();

        return redirect()->route('admin.shop')->with('message', ($product->published ? 'Saved. It is in the shop now.' : 'Saved. It is hidden from the shop.').$note);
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
