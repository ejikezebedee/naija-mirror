<?php

namespace App\Http\Controllers\Admin;

use App\Models\PaymentAttempt;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\ShopBookNote;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Models\StockMovement;
use App\Services\AuditLogger;
use App\Services\Shop\Finance\Books;
use App\Services\Shop\Finance\Documents;
use App\Services\Shop\Finance\Ledger;
use App\Services\Shop\Finance\Missing;
use App\Services\Shop\Finance\PieceCosts;
use App\Services\Shop\Stock;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Money the site cannot know about: the owner types it, and can take it back. */
class ShopBookCostsController
{
    public function __construct(private readonly Ledger $ledger, private readonly Books $books, private readonly AuditLogger $audit) {}

    public function index(Request $request): View
    {
        ShopBooksController::see();

        return view('admin.shop.books-costs', ['notes' => ShopBookNote::query()->with(['order:id,uuid', 'product:id,name'])->orderByDesc('day')->orderByDesc('id')->paginate(50), 'asked' => $request->only(['kind', 'order', 'purchase']),
            'products' => Product::query()->whereNull('archived_at')->orderBy('name')->pluck('name', 'id'), 'purchases' => Stock::hasBook() ? Purchase::query()->with(['supplier', 'lines'])->where('status', '!=', 'draft')->orderByDesc('id')->limit(100)->get() : collect(),
            'paid' => ShopBookNote::query()->where('kind', 'purchase_paid')->whereNull('withdrawn_at')->groupBy('purchase_id')->selectRaw('purchase_id, SUM(amount_minor) AS total')->pluck('total', 'purchase_id')]);
    }

    public function store(Request $request): RedirectResponse
    {
        ShopBooksController::write();
        $data = $this->typed($request, ['form' => ['required', 'uuid'], 'kind' => ['required', Rule::in(array_diff(array_keys(ShopBookNote::KINDS), ShopBookNote::GAPS))], 'day' => ['required', 'date_format:Y-m-d', 'after:2020-01-01', 'before_or_equal:'.now('UTC')->toDateString()],
            'about' => ['nullable', 'string', 'max:200'], 'product' => ['nullable', 'integer', Rule::exists('products', 'id')], 'order' => ['nullable', 'string', 'max:20'], 'purchase' => ['nullable', 'integer', Rule::exists('purchases', 'id')->whereNot('status', 'draft')]]);
        $needs = ShopBookNote::KINDS[$data['kind']][3];
        $order = $this->order($data['order'] ?? null, $needs === 'order');
        if ($needs === 'purchase') {
            $purchase = Purchase::query()->find($data['purchase'] ?? 0) ?? throw ValidationException::withMessages(['purchase' => 'Choose the purchase you paid.']);
            if ($purchase->currency !== $data['currency']) {
                throw ValidationException::withMessages(['currency' => 'This purchase is in '.$purchase->currency.'.']);
            }
        }
        $note = $this->keep($request, ['form' => $data['form'], 'kind' => $data['kind'], 'day' => $data['day'], 'currency' => $data['currency'], 'amount_minor' => $data['minor'], 'about' => $data['about'] ?? null,
            'order_id' => $order?->id, 'product_id' => $data['kind'] === 'advertising' ? $data['product'] ?? null : null, 'purchase_id' => $needs === 'purchase' ? $data['purchase'] ?? null : null]);

        return redirect()->route('admin.shop.books.costs')->with('message', $this->said($note));
    }

    /** The booking is taken back by its opposite; the note stays, so it can be seen later. */
    public function withdraw(Request $request, ShopBookNote $note): RedirectResponse
    {
        ShopBooksController::write();
        $done = $this->ledger->locked(function () use ($request, $note): bool {
            $now = ShopBookNote::query()->whereKey($note->id)->lockForUpdate()->firstOrFail();

            return $now->withdrawn_at === null && $now->update(['withdrawn_at' => now(), 'withdrawn_by' => $request->user()->id]);
        });
        if ($done) {
            $this->audit->record('shop.cost_taken_back', $note, ['kind' => $note->kind, 'amount' => $note->amount_minor, 'currency' => $note->currency]);
            $this->books->run(false);
        }

        return back()->with('message', 'Taken back.');
    }

    /** What nobody wrote down yet, newest orders first. */
    public function missing(Missing $missing, Documents $documents): View
    {
        ShopBooksController::see();
        $orders = Books::real()->with('items.product')->orderByDesc('paid_at')->orderByDesc('id')->paginate(100);

        return view('admin.shop.books-missing', ['orders' => $orders, 'gaps' => $missing->of($orders->getCollection()), 'disputes' => $missing->disputes(), 'purchases' => $missing->purchases(), 'deliveries' => array_slice($missing->deliveries(), 0, 50), 'lost' => $this->stories(array_slice($missing->lost(), 0, 50)), 'papers' => Gate::allows('shop.papers') ? $documents->stuck() : [], 'notBooked' => ShopOrder::query()->whereKey($missing->notBooked())->limit(50)->get()]);
    }

    /** What the pieces of one order line cost together, when no purchase says it. */
    public function pieces(Request $request, ShopOrderItem $item, Missing $missing): RedirectResponse
    {
        ShopBooksController::write();
        $order = Books::real()->with('items.product')->whereKey($item->order_id)->first();
        abort_if($order === null || $order->paid_at === null, 404);
        $data = $this->typed($request, []);
        $note = $this->ledger->locked(function () use ($request, $item, $order, $missing, $data): ShopBookNote {
            $open = collect($missing->of(ShopOrder::query()->whereKey($order->id)->get())[$order->id]['pieces'] ?? [])->firstWhere('id', $item->id);
            // Two clicks: the second one finds nothing open, because the first one is a note already.
            if ($open === null) {
                throw self::known();
            }
            if ($open['quantity'] === $open['owed']) {
                throw ValidationException::withMessages(['amount' => 'These pieces were not there when the buyer paid. Their cost is asked for when they are sent.']);
            }

            return $this->keep($request, ['form' => (string) \Illuminate\Support\Str::uuid(), 'kind' => 'pieces', 'day' => $order->paid_at->toDateString(), 'currency' => $data['currency'], 'amount_minor' => $data['minor'],
                'order_id' => $order->id, 'item_id' => $item->id, 'product_id' => $item->product_id, 'quantity' => $open['quantity'] - $open['owed']], false);
        });
        $this->books->run(false);

        return redirect()->route('admin.shop.books.missing')->with('message', $this->said($note));
    }

    /** What pieces cost that were lost, used, taken off by hand or arrived damaged. */
    public function lost(Request $request, StockMovement $movement, Missing $missing): RedirectResponse
    {
        ShopBooksController::write();
        abort_unless(in_array($movement->reason, [...PieceCosts::LOST, 'arrived_damaged'], true) && $movement->order_id === null, 404);
        $data = $this->typed($request, []);

        return $this->gap($request, function () use ($movement, $missing, $data): array {
            $open = collect($missing->lost())->firstWhere('id', $movement->id) ?? throw self::known();
            // The pieces of a purchase are in its currency.
            if ($open['currency'] !== Missing::ANY && $open['currency'] !== $data['currency']) {
                throw ValidationException::withMessages(['currency' => 'This purchase is in '.$open['currency'].'.']);
            }

            return ['kind' => 'lost', 'day' => $open['day'], 'currency' => $data['currency'], 'amount_minor' => $data['minor'], 'movement_id' => $movement->id, 'product_id' => $movement->product_id, 'quantity' => $open['quantity']];
        });
    }

    /** What the delivery of a purchase cost, when it was not typed before the purchase was ordered. */
    public function delivery(Request $request, Purchase $purchase, Missing $missing): RedirectResponse
    {
        ShopBooksController::write();
        $request->merge(['currency' => $purchase->currency]);
        $data = $this->typed($request, []);

        return $this->gap($request, function () use ($purchase, $missing, $data): array {
            $open = collect($missing->deliveries())->firstWhere('id', $purchase->id) ?? throw self::known();

            return ['kind' => 'purchase_delivery', 'day' => $open['day'], 'currency' => $purchase->currency, 'amount_minor' => $data['minor'], 'purchase_id' => $purchase->id];
        });
    }

    /** The bank's question is over, and the bank took no money. */
    public function dispute(Request $request, PaymentAttempt $attempt, Missing $missing): RedirectResponse
    {
        ShopBooksController::write();
        $answered = ShopBookNote::query()->where('kind', 'dispute_over')->where('order_id', $attempt->order_id)->whereNull('withdrawn_at')->exists();
        if ($attempt->dispute === 'closed' && $answered) {
            return redirect()->route('admin.shop.books.missing')->with('message', 'Written down.');
        }

        return $this->gap($request, function () use ($attempt, $missing): array {
            if ($attempt->dispute === 'open' || ! $missing->disputes()->contains('id', $attempt->id)) {
                throw ValidationException::withMessages(['amount' => 'The bank has not closed this question yet. The site hears of it from Paystack.']);
            }

            return ['kind' => 'dispute_over', 'day' => now('UTC')->toDateString(), 'currency' => $attempt->currency, 'amount_minor' => 0, 'order_id' => $attempt->order_id];
        });
    }

    /**
     * Writes down something from the list of what is missing. Two clicks wait for each other: the second finds nothing open.
     *
     * @param  callable(): array<string, mixed>  $values
     */
    private function gap(Request $request, callable $values): RedirectResponse
    {
        $note = $this->ledger->locked(fn (): ShopBookNote => $this->keep($request, ['form' => (string) \Illuminate\Support\Str::uuid()] + $values(), false));
        $this->books->run(false);

        return redirect()->route('admin.shop.books.missing')->with('message', $this->said($note));
    }

    private static function known(): ValidationException
    {
        return ValidationException::withMessages(['amount' => 'This cost is written down already.']);
    }

    /**
     * The lines of the stock history behind them, for the page.
     *
     * @param  list<array{id: int, product_id: int|null, quantity: int, currency: string, day: string}>  $lost
     * @return list<array{id: int, product_id: int|null, quantity: int, currency: string, day: string, what: string}>
     */
    private function stories(array $lost): array
    {
        $moves = $lost === [] ? collect() : StockMovement::query()->with('product')->whereKey(array_column($lost, 'id'))->get()->keyBy('id');

        return array_map(function (array $of) use ($moves): array {
            $move = $moves->get($of['id']);

            return $of + ['what' => ($move->product->name ?? 'A product').($move?->option === null ? '' : ', '.$move->option).' ('.lcfirst((string) $move?->label()).')'];
        }, $lost);
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed> with "minor"
     */
    private function typed(Request $request, array $rules): array
    {
        $currency = is_string($c = $request->input('currency')) ? $c : '';
        $request->merge(['amount' => Money::typed($request->input('amount'), $currency)]);
        $data = $request->validate($rules + ['currency' => ['required', Rule::in(array_keys(Money::CURRENCIES))], 'amount' => ['required', 'string', 'regex:/^\d{1,9}(\.\d{1,2})?$/']],
            ['amount.*' => 'Write an amount like 12.50.', 'day.*' => 'Choose a day that is not in the future.', 'kind.*' => 'Choose what it was.', 'currency.*' => 'Choose a currency.', 'purchase.*' => 'Choose the purchase you paid.']);

        return $data + ['minor' => Money::whole((string) $data['amount'])];
    }

    private function order(?string $number, bool $needed): ?ShopOrder
    {
        $found = $number === null || preg_match('/^[0-9a-f]{8}$/i', trim($number)) !== 1 ? collect() : Books::real()->where('uuid', 'like', strtolower(trim($number)).'%')->limit(2)->get();
        if ($found->count() !== 1 && ($needed || (string) $number !== '')) {
            throw ValidationException::withMessages(['order' => 'Write the number of a paid order, like 1A2B3C4D.']);
        }

        return $found->first();
    }

    /** @param  array<string, mixed>  $values */
    private function keep(Request $request, array $values, bool $book = true): ShopBookNote
    {
        // The same form sent twice is one note.
        $note = DB::transaction(fn () => ShopBookNote::query()->createOrFirst(['form' => $values['form']], $values + ['user_id' => $request->user()?->id]));
        if ($note->wasRecentlyCreated) {
            $this->audit->record('shop.cost_typed', $note, ['kind' => $note->kind, 'amount' => $note->amount_minor, 'currency' => $note->currency]);
        }
        if ($book) {
            $this->books->run(false);
        }

        return $note;
    }

    private function said(ShopBookNote $note): string
    {
        $closed = $this->ledger->closedUntil();

        return $closed !== null && $note->day->format('Y-m') <= $closed ? 'Written down. That month is closed, so it is counted in '.Carbon::parse($closed.'-01')->addMonth()->format('F Y').'.' : 'Written down.';
    }
}
