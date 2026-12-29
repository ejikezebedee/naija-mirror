<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ProductType;
use App\Models\Media;
use App\Models\Product;
use App\Models\ProductChange;
use App\Models\ProductRecall;
use App\Models\ProductCollection;
use App\Models\ShopOrderItem;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use App\Services\Media\ChunkedUpload;
use App\Services\Media\MediaIngestor;
use App\Services\Media\MediaPublisher;
use App\Services\Shop\Catalogue;
use App\Services\Shop\Files\Versions;
use App\Services\Shop\Legal\PriceMemory;
use App\Services\Shop\ProductFiles;
use App\Services\Shop\ProductImport;
use App\Services\Shop\Stock;
use App\Support\Barcode;
use App\Support\Csv;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The shop's products: one page to add, change, show, hide and delete them. */
class ProductController
{
    public function __construct(private readonly AuditLogger $audit, private readonly ContentCache $cache, private readonly ProductFiles $files, private readonly Stock $stock, private readonly Versions $versions) {}

    public function index(): View
    {
        Gate::authorize('shop.manage');

        $products = Product::query()->with('media')->orderBy('position')->orderByDesc('id')->get();
        Stock::knowOwed($products);

        return view('admin.shop.index', [
            'products' => $products->whereNull('archived_at')->values(),
            'archived' => $products->whereNotNull('archived_at')->values(),
            'collections' => Product::hasCatalogue() ? ProductCollection::query()->withCount('products')->orderBy('name')->get() : null,
        ]);
    }

    public function create(): View
    {
        Gate::authorize('shop.manage');

        return view('admin.shop.form', ['product' => new Product(['currency' => 'USD', 'published' => true, 'design_preview' => true]), 'collections' => $this->collections(), 'choices' => $this->choices(null)]);
    }

    public function store(Request $request, MediaIngestor $ingestor): RedirectResponse
    {
        Gate::authorize('shop.manage');

        return $this->save($request, new Product, $ingestor);
    }

    public function edit(Product $product): View
    {
        Gate::authorize('shop.manage');

        return view('admin.shop.form', ['product' => $product->load('media'), 'collections' => $this->collections(), 'choices' => $this->choices($product), 'changes' => Product::hasCatalogue() ? $product->history()->with('user')->limit(30)->get() : null] + (Stock::ready() ? [
            'variants' => $product->variants()->where('active', true)->get(),
            'movements' => $product->movements()->limit(30)->get(),
        ] : []));
    }

    public function update(Request $request, Product $product, MediaIngestor $ingestor): RedirectResponse
    {
        Gate::authorize('shop.manage');
        abort_if($product->archived_at !== null, 409);

        return $this->save($request, $product, $ingestor);
    }

    /** Out of the shop and out of the way, with its history and its orders kept. */
    public function archive(Product $product): RedirectResponse
    {
        $this->change($product, ['published' => false, 'publish_at' => null, 'archived_at' => now()], 'shop.product_archived');

        return redirect()->route('admin.shop')->with('message', 'Archived. You find it at the bottom of this page.');
    }

    public function restore(Product $product): RedirectResponse
    {
        $this->change($product, ['archived_at' => null], 'shop.product_restored');

        return redirect()->route('admin.shop.edit', $product)->with('message', 'It is back, and hidden until you tick “Show it in the shop”.');
    }

    /** A hidden copy to start from. The code, the numbers left and the buyers' file belong to the first one. */
    public function copy(Product $product): RedirectResponse
    {
        Gate::authorize('shop.manage');
        abort_unless(Product::hasCatalogue(), 404);
        $copy = $product->replicate(['slug', 'sku', 'barcode', 'file_path', 'file_name', 'file_size', 'sample_path', 'publish_at', 'archived_at']);
        $copy->fill(['name' => Str::limit($product->name, 150, '').' (copy)', 'published' => false, 'stock' => $product->options ? null : 0, 'options' => $product->options ? array_map(fn () => 0, $product->options) : null]);
        $copy->slug = Product::freeSlug($copy->name);
        DB::transaction(function () use ($copy, $product): void {
            $copy->save();
            $this->stock->record($copy, 'owner', null, auth()->user());
            $this->audit->record('shop.product_copied', $copy, ['from' => $product->name]);
        });

        return redirect()->route('admin.shop.edit', $copy)->with('message', 'This is the copy. It is hidden, and has 0 left until you change that.');
    }

    /** Every product as a table. */
    public function csv(): StreamedResponse
    {
        Gate::authorize('shop.manage');
        $rows = [['Name', 'Code', 'Kind', 'Colour', 'Collection', ...array_map(fn (string $code) => 'Price '.$code, array_keys(Money::WORLD)), 'Left', 'Shown', 'Address', 'Summary', 'Description', 'Tags', ...array_values(Product::SPECS)]];
        $names = Product::hasCatalogue() ? ProductCollection::query()->pluck('name', 'id') : collect();
        foreach (Product::query()->orderBy('position')->orderByDesc('id')->get() as $p) {
            $prices = $p->prices();
            $rows[] = [$p->name, $p->sku, $p->type->label(), $p->colour, $names[$p->collection_id] ?? null, ...array_map(fn (string $code) => isset($prices[$code]) ? Csv::money($prices[$code]) : null, array_keys(Money::WORLD)),
                $p->options ? collect($p->options)->map(fn ($left, $size) => $size.': '.($left ?? 'no limit'))->join(', ') : ($p->stock ?? 'no limit'), $p->archived_at ? 'archived' : ($p->published ? 'yes' : 'no'), $p->url(),
                $p->summary, $p->description, implode(', ', $p->tags ?? []), ...array_map(fn (string $key) => $p->specs[$key] ?? null, array_keys(Product::SPECS))];
        }
        $this->audit->record('shop.products_exported');

        return Csv::download('products-'.now()->toDateString().'.csv', $rows);
    }

    /** Adds and changes products from a table like the one above. First it is only looked at ("look"), then the same table comes back with what was seen. */
    public function import(Request $request, ProductImport $import): RedirectResponse|View
    {
        Gate::authorize('shop.manage');
        abort_unless(Product::hasCatalogue() && Stock::ready(), 404);
        try {
            if ($request->has('text')) {
                $request->validate(['text' => ['required', 'string', 'max:1500000'], 'seen' => ['required', 'string', 'max:64']]);
                $text = base64_decode((string) $request->input('text'), true);
                if ($text === false) {
                    throw ValidationException::withMessages(['table' => 'Choose the table again.']);
                }
                $done = $import->run($text, $request->user(), (string) $request->input('seen'));
                if ($done === null) {
                    return $this->look($import, $text, $request->user(), true);
                }
            } else {
                $request->validate(['table' => ['required', 'file', 'max:1024', 'extensions:csv,txt']], ['table.extensions' => 'Save the table as CSV first. In Excel: Save as, then “CSV UTF-8”.']);
                $text = (string) $request->file('table')->get();
                if ($request->boolean('look')) {
                    return $this->look($import, $text, $request->user(), false);
                }
                $done = $import->run($text, $request->user());
            }
        } catch (ValidationException $e) {
            throw $e->redirectTo(route('admin.shop')); // the page before may be this one, which only answers a form
        }
        $this->audit->record('shop.products_imported', null, $done);
        $this->cache->bump();

        return redirect()->route('admin.shop')->with('message', "{$done['added']} added (hidden until you show them), {$done['changed']} changed.");
    }

    private function look(ProductImport $import, string $text, User $user, bool $again): View
    {
        return view('admin.shop.import-look', $import->look($text, $user) + ['text' => base64_encode($text), 'again' => $again]);
    }

    /** The products ticked in the list. */
    public function together(Request $request): RedirectResponse
    {
        Gate::authorize('shop.manage');
        $data = $request->validate(['products' => ['required', 'array', 'max:500'], 'products.*' => ['integer'], 'do' => ['required', Rule::in(['show', 'hide', 'archive', 'collection', 'tag', 'untag', 'appear'])],
            'collection_id' => ['nullable', 'integer', Rule::exists('product_collections', 'id')],
            'tag' => ['nullable', 'required_if:do,tag,untag', 'string', 'max:40', 'not_regex:/,/'],
            'publish_at' => ['nullable', 'required_if:do,appear', 'date_format:Y-m-d\TH:i', ...($request->input('do') === 'appear' ? ['after:now'] : [])],
        ], ['products.required' => 'Tick the products first.', 'tag.required_if' => 'Write the tag first.', 'tag.not_regex' => 'One tag at a time, without a comma.', 'publish_at.required_if' => 'Choose the time first.', 'publish_at.after' => 'Choose a time that has not passed yet.']);
        $tag = trim((string) ($data['tag'] ?? ''));
        $at = isset($data['publish_at']) ? Carbon::createFromFormat('Y-m-d\TH:i', $data['publish_at'], 'UTC')->startOfMinute() : null;
        // Each looks at the product as it is under the lock. Null: this one stays as it is.
        [$values, $event] = match ($data['do']) {
            'show' => [fn (Product $p) => $p->waitsFor() === [] && ProductRecall::unsafe($p) === [] ? ['published' => true, 'publish_at' => null] : null, 'shop.product_shown'],
            'hide' => [fn (Product $p) => ['published' => false, 'publish_at' => null], 'shop.product_hidden'],
            'collection' => [fn (Product $p) => ['collection_id' => isset($data['collection_id']) ? (int) $data['collection_id'] : null], 'shop.product_changed'],
            'tag' => [fn (Product $p) => ['tags' => Product::tagsFrom(implode(',', [...($p->tags ?? []), $tag])) ?: null], 'shop.product_changed'],
            'untag' => [fn (Product $p) => ['tags' => array_values(array_filter($p->tags ?? [], fn (string $t) => mb_strtolower($t) !== mb_strtolower($tag))) ?: null], 'shop.product_changed'],
            'appear' => [fn (Product $p) => $p->published || ProductRecall::unsafe($p) !== [] ? null : ['publish_at' => $at], 'shop.product_changed'],
            default => [fn (Product $p) => ['published' => false, 'publish_at' => null, 'archived_at' => now()], 'shop.product_archived'],
        };
        $products = Product::query()->whereKey($data['products'])->when(Product::hasCatalogue(), fn ($q) => $q->whereNull('archived_at'))->orderBy('id')->get();
        $left = $products->reject(fn (Product $product) => $this->change($product, $values, $event));
        $done = $products->count() - $left->count();
        $why = $left->isEmpty() ? '' : ' Not changed: '.$left->pluck('name')->join(', ').'. '.($data['do'] === 'appear' ? 'They are in the shop already, or there is a safety notice about them.' : ($data['do'] === 'show' ? 'They wait for pictures you want first, or there is a safety notice about them.' : 'Somebody archived them.'));

        return redirect()->route('admin.shop')->with('message', ($done === 1 ? '1 product changed.' : $done.' products changed.').$why);
    }

    /**
     * @param  array<string, mixed>|\Closure(Product): (array<string, mixed>|null)  $values
     * @return bool false when the product stays as it is
     */
    private function change(Product $product, array|\Closure $values, string $event): bool
    {
        Gate::authorize('shop.manage');
        abort_unless(Product::hasCatalogue(), 404);
        $done = DB::transaction(function () use ($product, $values, $event): bool {
            $before = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            if ($before->archived_at !== null && $event !== 'shop.product_restored') {
                return false; // put away a moment ago by someone else
            }
            $values = $values instanceof \Closure ? $values($before) : $values;
            if ($values === null) {
                return false;
            }
            $after = (clone $before)->fill($values);
            Product::query()->whereKey($product->id)->update(array_intersect_key($after->getAttributes(), $values));
            ProductChange::remember($before, $after, auth()->user());
            PriceMemory::note($after);
            $this->audit->record($event, $product, ['name' => $product->name]);

            return true;
        });
        $this->cache->bump();

        return $done;
    }

    /** @return \Illuminate\Support\Collection<int, string>|null other products that can go with this one; null while that is switched off */
    private function choices(?Product $product): ?\Illuminate\Support\Collection
    {
        return Catalogue::open() ? Product::query()->whereNull('archived_at')->when($product !== null, fn ($q) => $q->whereKeyNot($product->id))->orderBy('name')->pluck('name', 'id') : null;
    }

    /** @return \Illuminate\Support\Collection<int, string> */
    private function collections(): \Illuminate\Support\Collection
    {
        return Product::hasCatalogue() ? ProductCollection::query()->orderBy('name')->pluck('name', 'id') : collect();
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
        $request->merge(['barcode' => Barcode::typed($request->input('barcode')), 'sku' => is_string($code = $request->input('sku')) && trim($code) !== '' ? mb_strtoupper(trim($code)) : null, 'prices' => Money::typedAll((array) $request->input('prices', []))]);
        $sameTime = $request->filled('publish_at') && $request->input('publish_at') === $request->input('publish_at_was');
        $untouched = $request->has(['published_was', 'publish_at_was']) && $request->boolean('published') === $request->boolean('published_was') && (string) $request->input('publish_at') === (string) $request->input('publish_at_was');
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
            ...(Product::hasCatalogue() ? [
                'summary' => ['nullable', 'string', 'max:200'],
                'colour' => ['nullable', 'string', 'max:60'],
                'barcode' => ['nullable', 'regex:/^(\d{8}|\d{12,14})$/', function (string $name, mixed $value, \Closure $fail): void {
                    if (! Barcode::isRight((string) $value)) {
                        $fail('One number in the barcode is wrong. Copy it again from the label.');
                    }
                }],
                'tags' => ['nullable', 'string', 'max:500'],
                'specs' => ['nullable', 'array:'.implode(',', array_keys(Product::SPECS))],
                'specs.*' => ['nullable', 'string', 'max:300'],
                'collection_id' => ['nullable', 'integer', Rule::exists('product_collections', 'id')],
                'design_preview' => ['nullable', 'boolean'],
                'publish_at' => ['nullable', 'date_format:Y-m-d\TH:i', ...($sameTime ? [] : ['after:now'])],
            ] : []),
            ...(Catalogue::ready() ? [
                'related' => ['nullable', 'array', 'max:'.(Catalogue::MOST_RELATED + 1)],
                'related.*' => ['integer', Rule::exists('products', 'id')],
                'wants' => ['nullable', 'array'],
                'wants.*' => [Rule::in(array_keys(Product::VIEWS))],
            ] : []),
            'remove_pictures' => ['nullable', 'array'],
            'remove_pictures.*' => [Rule::in(self::otherViews())],
        ], ['sku.regex' => 'Use letters, numbers and single dashes in the code, like TNM-001.', 'sku.unique' => 'Another product has this code.', 'publish_at.after' => 'Choose a time that has not passed yet, or leave it empty.', 'buy_url.url' => 'The checkout link must start with https://', 'prices.*.numeric' => 'Write the price like 39.99.', 'prices.*.decimal' => 'Write the price like 39.99.', 'prices.*.min' => 'A price cannot be below 0.', 'related.max' => 'Choose at most '.Catalogue::MOST_RELATED.' products that go with it.']);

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
        if ($sample !== null && ($sample['file_size'] > ProductFiles::MAX_SAMPLE_BYTES || $this->files->same($sample['file_path'], $file['file_path'] ?? $product->file_path) || $this->versions->isSold($sample['file_path']))) {
            throw ValidationException::withMessages(['sample_token' => 'Everyone can hear the sample, so do not use the whole song. Cut about 30 seconds of it (2 MB at most).']);
        }

        // The other way round: what everyone can open already is not sold.
        if ($file !== null && $this->versions->isPublic($product, $file['file_path'], $sample !== null || $request->boolean('remove_sample') ? null : $product->sample_path)) {
            throw ValidationException::withMessages(['file_token' => Versions::PUBLIC]);
        }

        $hidden = false;
        if ($request->hasFile('picture')) {
            $media = self::picture($request->file('picture'), $data['name'], $request->user(), $ingestor);
            $product->media_id = $media->id;
            $hidden = ! $media->isPublic();
        }
        $pictures = array_diff_key($product->pictures ?? [], array_flip($data['remove_pictures'] ?? []));
        foreach (self::otherViews() as $view) {
            $side = $request->file("pictures.$view");
            if (! $side instanceof UploadedFile) {
                continue;
            }
            $media = self::picture($side, $data['name'].', '.mb_strtolower(Product::VIEWS[$view]), $request->user(), $ingestor);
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
        // A form from before the last release does not have these boxes: it must not empty them.
        if (Product::hasCatalogue() && $request->has('design_preview')) {
            $specs = array_filter(array_map(fn (?string $text) => trim((string) $text), $data['specs'] ?? []), fn (string $text) => $text !== '');
            $values += [
                'summary' => $data['summary'] ?? null,
                'colour' => $data['colour'] ?? null,
                'barcode' => $data['barcode'] ?? null,
                'tags' => $this->tags((string) ($data['tags'] ?? '')) ?: null,
                'specs' => array_replace(array_intersect_key(array_fill_keys(array_keys(Product::SPECS), ''), $specs), $specs) ?: null,
                'collection_id' => isset($data['collection_id']) ? (int) $data['collection_id'] : null,
                'design_preview' => $request->boolean('design_preview') && $data['type'] === ProductType::Clothing->value,
                'publish_at' => isset($data['publish_at']) ? Carbon::createFromFormat('Y-m-d\TH:i', $data['publish_at'], 'UTC')->startOfMinute() : null,
            ];
            if ($values['publish_at']?->isPast()) {
                $values['publish_at'] = null; // it came while the form was open
            }
            if ($values['publish_at'] !== null) {
                $values['published'] = false;
            }
        } elseif (Product::hasCatalogue() && $isNew) {
            $values['design_preview'] = $data['type'] === ProductType::Clothing->value;
        }
        if (Catalogue::ready() && $request->has('plan')) {
            if (Catalogue::open()) {
                $values['related'] = array_slice(array_values(array_diff(array_unique(array_map('intval', $data['related'] ?? [])), [$product->id])), 0, Catalogue::MOST_RELATED) ?: null;
            }
            $values['wants'] = array_values(array_intersect(array_keys(Product::VIEWS), $data['wants'] ?? [])) ?: null;
        }
        if ($isNew) {
            // The address is set once, so links shared by buyers keep working when the name changes.
            $product->slug = Product::freeSlug($values['name']);
        }
        $oldFiles = DB::transaction(function () use ($product, $values, $options, $were, $stock, $data, $request, $untouched): array {
            // Something may have been sold since the form was opened: a number the owner did not touch stays as it is now.
            $now = $product->exists ? Product::query()->whereKey($product->id)->lockForUpdate()->first() : null;
            if ($now !== null) {
                abort_if($now->archived_at !== null, 409);
                $this->stock->record($now, 'correction');
                // Work on the product as it is now, not as it was when the form was sent. Only a new front picture comes along.
                $front = $product->isDirty('media_id') ? $product->media_id : $now->media_id;
                $product->setRawAttributes($now->getAttributes(), true);
                $product->media_id = $front;
                if ($untouched) {
                    // The product may have appeared by itself since the form was opened.
                    unset($values['published'], $values['publish_at']);
                }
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
            if ($product->published && ($product->waitsFor() !== [] || (! $now?->published && $now !== null && ProductRecall::unsafe($product) !== []))) {
                $product->published = false;
            }
            // The numbers are always written: this copy of the product may be older than the row.
            $product->save();
            Product::query()->whereKey($product->id)->toBase()->update(['options' => $options === [] ? null : json_encode($options), 'stock' => $stock]);
            $this->stock->record($product, 'owner', null, $request->user());
            if ($now !== null && Product::hasCatalogue()) {
                ProductChange::remember($now, $product, $request->user());
            }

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

    /** Whoever runs the products approves the shop's own pictures, unless the newsroom wants a second person for every picture. */
    public static function approvesPictures(User $user): bool
    {
        return MediaPublisher::singleEditorApproves($user) || (! config('newsroom.independent_approval') && $user->canAccess('shop.manage'));
    }

    /** A picture the library already has is used again: sending a form twice must not get stuck on it. */
    public static function picture(UploadedFile $file, string $alt, User $user, MediaIngestor $ingestor): Media
    {
        $media = $ingestor->existingCopy($file) ?? $ingestor->ingest($file, $user, ['alt' => $alt, 'credit' => (string) config('app.name'), 'license' => 'Own product picture']);
        if ($media->isNewsOnly()) {
            throw ValidationException::withMessages(['picture' => Media::NEWS_ONLY]);
        }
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

    /** @return list<string> "Sport, sport, Green" is two tags */
    private function tags(string $text): array
    {
        return Product::tagsFrom($text);
    }

    private function saved(Product $product): string
    {
        if ($product->publish_at !== null) {
            return 'Saved. It appears in the shop on '.$product->publish_at->format('j F Y, H:i').' UTC.';
        }
        if (! $product->published) {
            if (ProductRecall::unsafe($product) !== []) {
                return 'Saved. It is hidden from the shop. There is a safety notice about it: end the notice, or write there until which day the unsafe ones were sold.';
            }
            $waits = $product->waitsFor();

            return 'Saved. It is hidden from the shop'.($waits === [] ? '.' : ' until these pictures are there: '.implode(', ', $waits).'.');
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
}
