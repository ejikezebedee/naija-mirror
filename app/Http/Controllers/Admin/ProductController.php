<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ProductType;
use App\Models\Media;
use App\Models\Product;
use App\Models\ShopOrderItem;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use App\Services\Media\ChunkedUpload;
use App\Services\Media\MediaIngestor;
use App\Services\Media\MediaPublisher;
use App\Services\Shop\ProductFiles;
use App\Services\Shop\Stock;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** The shop's products: one page to add, change, show, hide and delete them. */
class ProductController
{
    public function __construct(private readonly AuditLogger $audit, private readonly ContentCache $cache, private readonly ProductFiles $files, private readonly Stock $stock) {}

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

        return view('admin.shop.form', ['product' => $product->load('media')] + (Stock::ready() ? [
            'variants' => $product->variants()->where('active', true)->get(),
            'movements' => $product->movements()->limit(30)->get(),
        ] : []));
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
        $this->files->delete($product->sample_path);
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
        $request->merge(['sku' => is_string($code = $request->input('sku')) && trim($code) !== '' ? mb_strtoupper(trim($code)) : null, 'prices' => Money::typedAll((array) $request->input('prices', []))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'sku' => ['nullable', 'string', 'max:40', 'regex:/^[A-Z0-9]+(-[A-Z0-9]+)*$/', ...(Stock::ready() ? [Rule::unique('products', 'sku')->ignore($product->id)] : [])],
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
            'sample_token' => ['nullable', 'uuid'],
            'remove_sample' => ['nullable', 'boolean'],
            'size_guide' => ['nullable', 'string', 'max:2000'],
            'details' => ['nullable', 'string', 'max:2000'],
            'position' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'published' => ['nullable', 'boolean'],
            'picture' => $picture = ['nullable', 'file', 'max:'.config('media.max_upload_kb'), 'mimetypes:image/jpeg,image/png,image/webp'],
            'pictures' => ['nullable', 'array:'.implode(',', self::otherViews())],
            'pictures.*' => $picture,
            'remove_pictures' => ['nullable', 'array'],
            'remove_pictures.*' => [Rule::in(self::otherViews())],
        ], ['sku.regex' => 'Use letters, numbers and single dashes in the code, like TNM-001.', 'sku.unique' => 'Another product has this code.', 'buy_url.url' => 'The checkout link must start with https://', 'prices.*.numeric' => 'Write the price like 39.99.', 'prices.*.decimal' => 'Write the price like 39.99.', 'prices.*.min' => 'A price cannot be below 0.']);

        $prices = $this->prices($data['prices'] ?? []);
        $options = $this->sizes((string) ($data['sizes'] ?? ''));
        $were = $this->sizes((string) ($data['sizes_were'] ?? ''));
        $stock = $options === [] && isset($data['stock']) ? (int) $data['stock'] : null;
        $file = isset($data['file_token']) ? $this->files->uploaded($request->user(), $data['file_token']) : null;
        if (isset($data['file_token']) && $file === null) {
            throw ValidationException::withMessages(['file_token' => 'Choose the file for buyers again. The upload was not kept.']);
        }

        $guide = $this->guide((string) ($data['size_guide'] ?? ''));
        $sample = isset($data['sample_token']) ? $this->files->uploaded($request->user(), $data['sample_token']) : null;
        if (isset($data['sample_token']) && ! in_array(pathinfo((string) ($sample['file_path'] ?? ''), PATHINFO_EXTENSION), ProductFiles::SOUND, true)) {
            throw ValidationException::withMessages(['sample_token' => 'Choose the sample again: an MP3 or M4A sound file.']);
        }
        if ($sample !== null && ($sample['file_size'] > ProductFiles::MAX_SAMPLE_BYTES || $this->files->same($sample['file_path'], $file['file_path'] ?? $product->file_path))) {
            throw ValidationException::withMessages(['sample_token' => 'Everyone can hear the sample, so do not use the whole song. Cut about 30 seconds of it (2 MB at most).']);
        }

        $hidden = false;
        if ($request->hasFile('picture')) {
            $media = $this->picture($request->file('picture'), $data['name'], $request->user(), $ingestor);
            $product->media_id = $media->id;
            $hidden = ! $media->isPublic();
        }
        $pictures = array_diff_key($product->pictures ?? [], array_flip($data['remove_pictures'] ?? []));
        foreach (self::otherViews() as $view) {
            $side = $request->file("pictures.$view");
            if (! $side instanceof UploadedFile) {
                continue;
            }
            $media = $this->picture($side, $data['name'].', '.mb_strtolower(Product::VIEWS[$view]), $request->user(), $ingestor);
            $pictures[$view] = $media->id;
            $hidden = $hidden || ! $media->isPublic();
        }
        $note = $hidden ? ' A new picture appears after it is approved in the media library.' : '';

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
            'pictures' => $pictures ?: null,
            'size_guide' => $guide ?: null,
            'details' => isset($data['details']) ? trim(str_replace("\r\n", "\n", $data['details'])) : null,
        ] + ($file ?? []);
        if ($sample !== null || $request->boolean('remove_sample')) {
            $values['sample_path'] = $sample['file_path'] ?? null;
        }
        if (Stock::ready()) {
            $values['sku'] = $data['sku'] ?? null;
        }
        if ($isNew) {
            // The address is set once, so links shared by buyers keep working when the name changes.
            $product->slug = $this->freeSlug($values['name']);
        }
        $oldFiles = DB::transaction(function () use ($product, $values, $options, $were, $stock, $data, $request): array {
            // Something may have been sold since the form was opened: a number the owner did not touch stays as it is now.
            $now = $product->exists ? Product::query()->whereKey($product->id)->lockForUpdate()->first() : null;
            if ($now !== null) {
                $this->stock->record($now, 'correction');
            }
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
            $this->stock->record($product, 'owner', null, $request->user());

            return [$now?->file_path, $now?->sample_path];
        });
        array_map($this->files->delete(...), $oldFiles);
        $this->audit->record($isNew ? 'shop.product_added' : 'shop.product_changed', $product, ['name' => $product->name, 'published' => $product->published]);
        $this->cache->bump();

        return redirect()->route('admin.shop')->with('message', $this->saved($product).$note);
    }

    /** @return list<string> every side but the front, which has its own box */
    private static function otherViews(): array
    {
        return array_values(array_diff(array_keys(Product::VIEWS), ['front']));
    }

    /** A picture the library already has is used again: sending a form twice must not get stuck on it. */
    /** Whoever runs the products approves the shop's own pictures, unless the newsroom wants a second person for every picture. */
    public static function approvesPictures(User $user): bool
    {
        return MediaPublisher::singleEditorApproves($user) || (! config('newsroom.independent_approval') && $user->canAccess('shop.manage'));
    }

    private function picture(UploadedFile $file, string $alt, User $user, MediaIngestor $ingestor): Media
    {
        $media = $ingestor->existingCopy($file) ?? $ingestor->ingest($file, $user, ['alt' => $alt, 'credit' => (string) config('app.name'), 'license' => 'Own product picture']);
        if ($media->status === Media::STAGING && self::approvesPictures($user) && $media->canBeApproved()) {
            $media = app(MediaPublisher::class)->approve($media, $user);
        }

        return $media;
    }

    /**
     * One size on each line, "M: 52 x 72": centimetres across the chest, then the length.
     *
     * @return array<string, array{0: float, 1: float}>
     */
    private function guide(string $text): array
    {
        $sizes = [];
        foreach (array_filter(array_map('trim', preg_split('/\R/u', $text) ?: []), fn (string $line) => $line !== '') as $line) {
            if (preg_match('/^([^:\x00-\x1F]{1,40}?)\s*:\s*(\d{1,3}(?:[.,]\d)?)\s*(?:cm)?\s*[x×*]\s*(\d{1,3}(?:[.,]\d)?)\s*(?:cm)?$/ui', $line, $m) !== 1) {
                throw ValidationException::withMessages(['size_guide' => "“{$line}” is not clear. Write one size on each line, width then length in centimetres, for example “M: 52 x 72”."]);
            }
            $sizes[$m[1]] = [(float) str_replace(',', '.', $m[2]), (float) str_replace(',', '.', $m[3])];
        }

        return array_slice($sizes, 0, 30, true);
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
