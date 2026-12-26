<?php

namespace App\Http\Controllers\Admin;

use App\Jobs\SendRecallNotice;
use App\Models\Product;
use App\Models\ProductChange;
use App\Models\ProductRecall;
use App\Models\ProductRecallNotice;
use App\Models\ShopOrder;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use App\Services\Shop\OrderDesk;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Recalls and safety warnings: written, published and sent to buyers by a person. */
final class ShopRecallController
{
    public function __construct(private readonly AuditLogger $audit, private readonly ContentCache $cache, private readonly OrderDesk $desk) {}

    public function index(): View
    {
        $this->allow();

        return view('admin.shop.recalls', ['recalls' => ProductRecall::query()->withCount(['notices as told' => fn ($q) => $q->where('status', 'sent')])->orderByDesc('id')->get(), 'products' => $this->products()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->allow();
        $data = $request->validate(['product_id' => ['required', 'integer', Rule::exists('products', 'id')], 'kind' => ['required', Rule::in(array_keys(ProductRecall::KINDS))]], ['product_id.*' => 'Choose the product.', 'kind.*' => 'Choose what it is.']);
        $product = Product::query()->findOrFail($data['product_id']);
        $recall = ProductRecall::query()->create($data + ['product_name' => $product->name, 'status' => 'draft', 'user_id' => $request->user()?->id]);
        $this->audit->record('shop.recall_started', $recall, ['product' => $product->name, 'kind' => $recall->kind]);

        return redirect()->route('admin.shop.recalls.show', $recall)->with('message', 'Started. Nobody outside sees it yet.');
    }

    public function show(ProductRecall $recall): View
    {
        $this->allow();
        $recall->load('product');

        return view('admin.shop.recall', ['recall' => $recall, 'missing' => $recall->missing(), 'affected' => $recall->affected()->count(), 'untold' => $recall->untold()->count(),
            'orders' => $recall->affected()->with('items')->orderByDesc('paid_at')->paginate(50), 'told' => $recall->notices()->pluck('status', 'order_id')]);
    }

    public function update(Request $request, ProductRecall $recall): RedirectResponse
    {
        $this->allow();
        abort_if($recall->status === 'ended', 409);
        $data = $request->validate(['kind' => ['required', Rule::in(array_keys(ProductRecall::KINDS))], 'sizes' => ['nullable', 'array'], 'sizes.*' => ['string', Rule::in(array_map(strval(...), array_keys($recall->product->options ?? [])))],
            'sold_from' => ['nullable', 'date_format:Y-m-d'], 'sold_until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:sold_from'], 'identifier' => ['nullable', 'string', 'max:200'],
            'hazard' => ['nullable', 'string', 'max:3000'], 'hazard_de' => ['nullable', 'string', 'max:3000'], 'todo' => ['nullable', 'string', 'max:3000'], 'todo_de' => ['nullable', 'string', 'max:3000'],
            'remedies' => ['nullable', 'array'], 'remedies.*' => [Rule::in(array_keys(ProductRecall::REMEDIES))], 'phone' => ['nullable', 'string', 'max:60', 'regex:/^[0-9 +()\/-]{5,60}$/D']],
            ['sold_until.after_or_equal' => 'The last day cannot be before the first.', 'phone.regex' => 'Write a phone number.']);
        $text = fn (string $key) => isset($data[$key]) ? trim(str_replace("\r\n", "\n", $data[$key])) : null;
        $recall->fill(['kind' => $data['kind'], 'sizes' => ($data['sizes'] ?? []) ?: null, 'sold_from' => $data['sold_from'] ?? null, 'sold_until' => $data['sold_until'] ?? null, 'identifier' => $data['identifier'] ?? null,
            'hazard' => $text('hazard'), 'hazard_de' => $text('hazard_de'), 'todo' => $text('todo'), 'todo_de' => $text('todo_de'),
            'remedies' => $data['kind'] === 'recall' ? (($data['remedies'] ?? []) ?: null) : null, 'only_one' => $request->boolean('only_one'), 'phone' => $data['phone'] ?? null]);
        // What everybody reads now must stay complete.
        if ($recall->status === 'published' && $recall->missing() !== []) {
            throw ValidationException::withMessages(['recall' => 'This is public, so it cannot be saved without: '.implode('; ', $recall->missing()).'.']);
        }
        $changed = array_keys($recall->getDirty());
        $known = $recall->status === 'published' ? ProductRecall::query()->findOrFail($recall->id)->affected()->pluck('id')->all() : [];
        $recall->save();
        $this->audit->record('shop.recall_changed', $recall, ['product' => $recall->product_name, 'changed' => $changed]);
        $this->cache->bump();
        // Somebody may have decided about the others already.
        $held = $recall->status === 'published' ? $this->hold($recall, $known, $request->user()) : 0;

        return redirect()->route('admin.shop.recalls.show', $recall)->with('message', 'Saved.'.$this->waiting($held));
    }

    public function publish(Request $request, ProductRecall $recall): RedirectResponse
    {
        $this->allow();
        $request->validate(['sure' => ['accepted'], 'stop' => ['nullable', 'boolean']], ['sure.*' => 'Tick that you checked it.']);
        DB::transaction(function () use ($request, $recall): void {
            $now = ProductRecall::query()->whereKey($recall->id)->lockForUpdate()->firstOrFail();
            abort_unless($now->status === 'draft', 409);
            if ($now->missing() !== []) {
                throw ValidationException::withMessages(['recall' => 'It still needs: '.implode('; ', $now->missing()).'.']);
            }
            $now->update(['status' => 'published', 'published_at' => now()]);
            if ($request->boolean('stop') && ($before = Product::query()->whereKey($now->product_id)->lockForUpdate()->first()) !== null) {
                $after = clone $before;
                $after->update(['published' => false] + (Product::hasCatalogue() ? ['publish_at' => null] : []));
                ProductChange::remember($before, $after, $request->user());
            }
            $this->audit->record('shop.recall_published', $now, ['product' => $now->product_name, 'kind' => $now->kind, 'sale_stopped' => $request->boolean('stop')]);
        });
        $this->cache->bump();
        $held = $this->hold($recall->refresh(), [], $request->user());

        return redirect()->route('admin.shop.recalls.show', $recall)->with('message', 'Everybody can read it now. The buyers are not told yet: press the button below for that.'.$this->waiting($held));
    }

    /**
     * What is paid and still here does not leave until somebody ends the hold of that order.
     *
     * @param  array<int, mixed>  $known  orders to leave as they are
     */
    private function hold(ProductRecall $recall, array $known, ?User $user): int
    {
        if (! OrderDesk::isOn()) {
            return 0;
        }

        return $recall->affected()->where('status', ShopOrder::PAID)->where('needs_delivery', true)->whereNull('sent_at')->orderBy('id')->get()
            ->reject(fn (ShopOrder $order) => in_array($order->id, $known, true))->filter(fn (ShopOrder $order) => $this->desk->hold($order, 'recall', $user))
            ->each(fn (ShopOrder $order) => $this->audit->record('shop.order_held', $order, ['recall' => $recall->id]))->count();
    }

    private function waiting(int $held): string
    {
        return $held === 0 ? '' : ' '.($held === 1 ? 'One order that was not sent yet is' : $held.' orders that were not sent yet are').' on hold now.';
    }

    /** Emails every buyer who has not been told. Only this button does it. */
    public function tell(Request $request, ProductRecall $recall): RedirectResponse
    {
        $this->allow();
        abort_unless($recall->status === 'published', 409);
        $request->validate(['sure' => ['accepted']], ['sure.*' => 'Tick that you want to email them now.']);
        $many = 0;
        foreach ($recall->untold()->select('id')->lazyById(200) as $order) {
            $notice = DB::transaction(function () use ($recall, $order, $request): ?ProductRecallNotice {
                $said = $recall->notices()->where('order_id', $order->id)->lockForUpdate()->first();
                if ($said !== null) {
                    $again = $said->status === 'failed' || ($said->status !== 'sent' && $said->updated_at < now()->subMinutes(ProductRecall::STUCK));

                    return $again && $said->forceFill(['status' => 'waiting', 'user_id' => $request->user()?->id, 'updated_at' => now()])->save() ? $said : null;
                }

                return ProductRecallNotice::query()->insertOrIgnore(['recall_id' => $recall->id, 'order_id' => $order->id, 'status' => 'waiting', 'user_id' => $request->user()?->id, 'created_at' => now(), 'updated_at' => now()]) === 1
                    ? $recall->notices()->where('order_id', $order->id)->first() : null;
            });
            if ($notice !== null) {
                SendRecallNotice::dispatch($notice->id);
                $many++;
            }
        }
        $this->audit->record('shop.recall_told', $recall, ['product' => $recall->product_name, 'buyers' => $many]);

        return redirect()->route('admin.shop.recalls.show', $recall)->with('message', $many === 0 ? 'Everybody was told already.' : ($many === 1 ? 'One email is on its way.' : $many.' emails are on their way.').' Below you see which ones went out.');
    }

    public function end(ProductRecall $recall): RedirectResponse
    {
        $this->allow();
        abort_unless($recall->status === 'published', 409);
        $recall->update(['status' => 'ended', 'ended_at' => now()]);
        $this->audit->record('shop.recall_ended', $recall, ['product' => $recall->product_name]);
        $this->cache->bump();

        return redirect()->route('admin.shop.recalls')->with('message', 'It is no longer on the public page. It stays in this list.');
    }

    public function destroy(ProductRecall $recall): RedirectResponse
    {
        $this->allow();
        abort_unless($recall->status === 'draft', 409);
        $this->audit->record('shop.recall_draft_deleted', $recall, ['product' => $recall->product_name]);
        $recall->delete();

        return redirect()->route('admin.shop.recalls')->with('message', 'The draft is deleted.');
    }

    /** @return \Illuminate\Support\Collection<int, string> */
    private function products(): \Illuminate\Support\Collection
    {
        return Product::query()->where('type', 'clothing')->orderBy('name')->pluck('name', 'id');
    }

    private function allow(): void
    {
        Gate::authorize('shop.recalls');
        abort_unless(ProductRecall::ready(), 404);
    }
}
