<?php

namespace App\Http\Controllers\Admin;

use App\Models\Product;
use App\Models\ProductFileRule;
use App\Models\ProductVersion;
use App\Models\ShopFileDownload;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use App\Services\Shop\Files\FileRights;
use App\Services\Shop\Files\Versions;
use App\Services\Shop\ProductFiles;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** The file of a song or a digital product: its versions, the owner's rules, the preview, and what one buyer may download. */
final class ProductFileController
{
    public function __construct(private readonly AuditLogger $audit, private readonly ContentCache $cache, private readonly ProductFiles $files, private readonly Versions $versions) {}

    public function edit(Product $product): View
    {
        $this->allow($product);
        $versions = ProductVersion::query()->where('product_id', $product->id)->orderByDesc('number')->get();

        return view('admin.shop.files', ['product' => $product, 'versions' => $versions, 'rule' => ProductFileRule::query()->where('product_id', $product->id)->first() ?? new ProductFileRule,
            'counts' => ShopFileDownload::query()->whereIn('version_id', $versions->modelKeys())->toBase()->selectRaw('version_id, COUNT(*) AS many')->groupBy('version_id')->pluck('many', 'version_id'),
            'asked' => \App\Models\ShopFileRight::query()->where('tell', true)->where('updates', true)->whereHas('item', fn ($q) => $q->where('product_id', $product->id))->count()]);
    }

    /** The rules for new buyers, and the preview. */
    public function update(Request $request, Product $product): RedirectResponse
    {
        $this->allow($product);
        abort_if($product->archived_at !== null, 409);
        $data = $request->validate(['most' => ['nullable', 'integer', 'min:1', 'max:1000'], 'days' => ['nullable', 'integer', 'min:1', 'max:3650'], 'licence' => ['nullable', 'string', 'max:5000'],
            'updates' => ['nullable', 'boolean'], 'preview_token' => ['nullable', 'uuid'], 'remove_preview' => ['nullable', 'boolean']],
            ['most.*' => 'Write a number from 1 to 1000, or leave it empty for no limit.', 'days.*' => 'Write a number of days from 1 to 3650, or leave it empty for no limit.']);
        $rule = ProductFileRule::query()->firstOrNew(['product_id' => $product->id]);
        $old = $rule->preview_path;
        $rule->fill(['most' => isset($data['most']) ? (int) $data['most'] : null, 'days' => isset($data['days']) ? (int) $data['days'] : null,
            'licence' => isset($data['licence']) ? trim(str_replace("\r\n", "\n", $data['licence'])) : null, 'updates' => $request->boolean('updates')]);
        if (isset($data['preview_token'])) {
            $rule->fill($this->preview($request, $data['preview_token'], $product));
        } elseif ($request->boolean('remove_preview')) {
            $rule->fill(['preview_path' => null, 'preview_name' => null]);
        }
        $rule->save();
        if ($old !== $rule->preview_path) {
            $this->files->delete($old);
        }
        $this->audit->record('shop.file_rules', $product, ['name' => $product->name] + $rule->only(['most', 'days', 'updates', 'preview_name']));
        $this->cache->bump();

        return redirect()->route('admin.shop.files', $product)->with('message', 'Saved. It counts for new orders. People who bought it before keep what they were promised.');
    }

    /** @return array{preview_path: string, preview_name: string} */
    private function preview(Request $request, string $token, Product $product): array
    {
        $file = $this->files->uploaded($request->user(), $token);
        if ($file === null || ! in_array(strtolower(pathinfo($file['file_path'], PATHINFO_EXTENSION)), ProductFiles::PREVIEW, true)) {
            throw ValidationException::withMessages(['preview_token' => 'Choose the preview again: a PDF, JPG or PNG file.']);
        }
        if ($file['file_size'] > ProductFiles::MAX_PREVIEW_BYTES || $this->versions->isSold($file['file_path'])) {
            throw ValidationException::withMessages(['preview_token' => 'Everyone can open the preview, so do not use the whole file. Choose a few pages or a picture (10 MB at most).']);
        }

        return ['preview_path' => $file['file_path'], 'preview_name' => $file['file_name']];
    }

    /** A new version, sold from now on. */
    public function add(Request $request, Product $product): RedirectResponse
    {
        $this->allow($product);
        abort_if($product->archived_at !== null, 409);
        $data = $request->validate(['file_token' => ['required', 'uuid'], 'label' => ['nullable', 'string', 'max:40', 'not_regex:/[\x00-\x1F\x7F]/'], 'note' => ['nullable', 'string', 'max:1000'], 'tell' => ['nullable', 'boolean']], ['file_token.required' => 'Choose the new file first.']);
        $file = $this->files->uploaded($request->user(), $data['file_token']);
        if ($file === null) {
            throw ValidationException::withMessages(['file_token' => 'Choose the file again. The upload was not kept.']);
        }
        $version = $this->versions->add($product, $file, $data['label'] ?? null, $data['note'] ?? null, $request->boolean('tell'), $request->user());
        $this->audit->record('shop.file_version', $product, ['name' => $product->name, 'version' => $version->number, 'file' => $version->file_name]);
        $this->cache->bump();

        return redirect()->route('admin.shop.files', $product)->with('message', 'The new version is on sale.'.($version->tell && FileRights::isOn() ? ' Buyers who asked get an email within an hour.' : ''));
    }

    public function useAgain(Product $product, ProductVersion $version): RedirectResponse
    {
        $this->allow($product);
        abort_unless($version->product_id === $product->id && $product->archived_at === null, 404);
        $this->versions->useAgain($version);
        $this->audit->record('shop.file_version_again', $product, ['name' => $product->name, 'version' => $version->number]);
        $this->cache->bump();

        return redirect()->route('admin.shop.files', $product)->with('message', 'Version '.$version->name().' is sold again.');
    }

    public function destroy(Product $product, ProductVersion $version): RedirectResponse
    {
        $this->allow($product);
        abort_unless($version->product_id === $product->id, 404);
        $this->versions->delete($version);
        $this->audit->record('shop.file_version_deleted', $product, ['name' => $product->name, 'version' => $version->number]);

        return redirect()->route('admin.shop.files', $product)->with('message', 'Version '.$version->name().' is deleted.');
    }

    /** What one buyer may do with one file: once more, longer, closed, open again. */
    public function right(Request $request, ShopOrder $order, ShopOrderItem $item, FileRights $rights): RedirectResponse
    {
        Gate::authorize('shop.orders');
        Gate::authorize('shop.care');
        abort_unless(FileRights::ready() && $rights->of($order, $item) !== null, 404);
        $data = $request->validate(['do' => ['required', Rule::in(['more', 'longer', 'stop', 'open'])], 'days' => ['required_if:do,longer', 'nullable', 'integer', 'min:1', 'max:3650']]);
        $right = $rights->right($item);
        match ($data['do']) {
            'more' => $right->increment('extra'),
            'longer' => $right->update(['longer_until' => now()->addDays((int) $data['days'])]),
            'stop' => $right->update(['stopped_at' => now()]),
            default => $right->update(['stopped_at' => null]),
        };
        $this->audit->record('shop.file_right', $order, ['order' => $order->number(), 'file' => $item->name, 'do' => $data['do'], 'days' => $data['days'] ?? null]);

        return redirect()->route('admin.shop.order', $order)->with('message', match ($data['do']) {
            'more' => 'The buyer can download it once more.', 'longer' => 'The buyer can download it for '.$data['days'].' more days.', 'stop' => 'The download is closed for this buyer.', default => 'The download is open again.',
        });
    }

    private function allow(Product $product): void
    {
        Gate::authorize('shop.manage');
        abort_unless(Versions::ready() && ! $product->isPosted(), 404);
    }
}
