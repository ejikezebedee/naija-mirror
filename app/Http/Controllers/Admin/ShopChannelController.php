<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Public\ShopChannelController as PublicFile;
use App\Models\Product;
use App\Models\ShopChannel;
use App\Models\ShopChannelProduct;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use App\Services\Shop\Channels\ChannelKind;
use App\Services\Shop\Channels\Channels;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Files with the products for other sites. Each is off until the owner turns it on here; the site itself contacts nobody. */
final class ShopChannelController
{
    public function __construct(private readonly AuditLogger $audit, private readonly ContentCache $cache) {}

    public function index(): View
    {
        $this->allow();

        return view('admin.shop.channels', ['channels' => array_map(Channels::of(...), ChannelKind::cases())]);
    }

    public function show(string $channel): View
    {
        $one = Channels::of($this->kind($channel));

        return view('admin.shop.channel', ['channel' => $one, 'products' => Channels::products($one)]);
    }

    public function update(Request $request, string $channel): RedirectResponse
    {
        $kind = $this->kind($channel);
        $data = $request->validate(['on' => ['required', 'boolean'], 'currency' => ['required', Rule::in(array_keys(Money::WORLD))]], ['currency.*' => 'Choose a currency.']);
        $one = $this->saved($kind);
        $one->update(['is_on' => (bool) $data['on'], 'currency' => $data['currency']]);
        $this->audit->record('shop.channel', $one, ['channel' => $kind->value, 'on' => $one->is_on, 'currency' => $one->currency]);

        return $this->back($kind, $one->is_on ? 'The file is on. Only who has its address can read it.' : 'The file is off. Nobody can read it.');
    }

    /** The old address stops working at once. */
    public function address(string $channel): RedirectResponse
    {
        $kind = $this->kind($channel);
        $one = $this->saved($kind);
        $one->update(['token' => ShopChannel::newToken()]);
        $this->audit->record('shop.channel_address', $one, ['channel' => $kind->value]);

        return $this->back($kind, 'The file has a new address. Give it to the other site; the old one does not work any more.');
    }

    public function product(Request $request, string $channel, Product $product): RedirectResponse
    {
        $kind = $this->kind($channel);
        $data = $request->validate(['title' => ['nullable', 'string', 'max:150', 'not_regex:/[\x00-\x1F\x7F]/'], 'description' => ['nullable', 'string', 'max:5000'], 'left_out' => ['nullable', 'boolean']]);
        $one = $this->saved($kind);
        ShopChannelProduct::query()->updateOrCreate(['channel_id' => $one->id, 'product_id' => $product->id], ['title' => $data['title'] ?? null, 'description' => $data['description'] ?? null, 'left_out' => $request->boolean('left_out')]);
        $this->audit->record('shop.channel_product', $one, ['channel' => $kind->value, 'product' => $product->id, 'left_out' => $request->boolean('left_out')]);

        return $this->back($kind, 'Saved.');
    }

    /** To look at, also while the file is off. */
    public function file(string $channel): Response
    {
        $kind = $this->kind($channel);
        $file = PublicFile::file($kind, Channels::lines(Channels::of($kind)), true);
        $file->headers->add(['Cache-Control' => 'private, no-store', 'Content-Disposition' => 'attachment; filename="products-'.$kind->value.($kind->isXml() ? '.xml"' : '.csv"')]);

        return $file;
    }

    private function saved(ChannelKind $kind): ShopChannel
    {
        $new = Channels::of($kind);

        return $new->exists ? $new : ShopChannel::query()->createOrFirst(['key' => $kind->value], ['token' => $new->token, 'currency' => $new->currency]);
    }

    private function back(ChannelKind $kind, string $message): RedirectResponse
    {
        $this->cache->bump();

        return redirect()->route('admin.shop.channel', $kind->value)->with('message', $message);
    }

    private function kind(string $channel): ChannelKind
    {
        $this->allow();

        return ChannelKind::tryFrom($channel) ?? abort(404);
    }

    private function allow(): void
    {
        Gate::authorize('shop.settings');
        abort_unless(Channels::ready(), 404);
    }
}
