<?php

namespace App\Http\Controllers\Admin;

use App\Models\Product;
use App\Models\Setting;
use App\Models\ShopBooking;
use App\Services\AuditLogger;
use App\Services\Shop\Finance\Accounts;
use App\Services\Shop\Finance\Books;
use App\Services\Shop\Finance\Comparison;
use App\Services\Shop\Finance\Figures;
use App\Services\Shop\Finance\Ledger;
use App\Services\Shop\Finance\Margins;
use App\Services\Shop\Finance\Missing;
use App\Services\Shop\Finance\Profit;
use App\Support\Csv;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The shop's books for the owner: what came in, what it cost and what is left, in words. */
class ShopBooksController
{
    /** The lines of the overview: the key in Figures, the words, and the key that says whether it is known. */
    public const LINES = [
        'revenue' => ['Sales, with delivery and gift wrapping', null], 'discounts' => ['Discounts and points', null], 'refunds' => ['Money given back', null], 'tax' => ['Tax inside the sales', null], 'net' => ['Net sales', 'netKnown'],
        'goods' => ['What the products cost you', 'goodsKnown'], 'gross' => ['Gross profit', 'grossKnown'], 'selling' => ['Fees, carriers, commissions, packaging and returns', 'sellingKnown'], 'contribution' => ['Left after each sale', 'contributionKnown'],
        'running' => ['Advertising, lost goods and other running costs', 'runningKnown'], 'profit' => ['Left in the end', 'profitKnown'],
    ];

    public function __construct(private readonly Ledger $ledger, private readonly AuditLogger $audit) {}

    public function index(Request $request, Figures $figures, Missing $missing, Margins $margins): View
    {
        self::see();
        [$from, $to, $period] = ShopFiguresController::period($request);

        return view('admin.shop.books', ['from' => $from, 'to' => $to, 'period' => $period, 'figures' => $figures->between($from, $to), 'open' => $figures->open($to), 'cash' => $figures->cash($from, $to),
            'notBooked' => $missing->notBooked(), 'disputes' => $missing->disputes(), 'warnings' => $margins->warnings()]);
    }

    public function csv(Request $request, Figures $figures): StreamedResponse
    {
        self::see();
        [$from, $to] = ShopFiguresController::period($request);
        $rows = [['What', 'Currency', 'Amount', 'Note'], ['From', '', $from->toDateString(), ''], ['To', '', $to->toDateString(), '']];
        foreach ($figures->between($from, $to) as $currency => $of) {
            foreach (self::LINES as $key => [$name]) {
                $sure = self::sure($of, $key);
                $rows[] = [$name, $currency, $sure ? Csv::money($of[$key]) : ['split' => 'in two currencies', 'later' => 'not complete', 'missing' => 'unknown'][$why = self::why($of, $key)], $sure ? '' : ($why === 'later' ? 'Without what was booked later: ' : 'Without the missing costs: ').Csv::money($of[$key])];
            }
            foreach ($of['later'] as $key => $minor) {
                $rows[] = ['Booked later for these days: '.self::LINES[$key][0], $currency, Csv::money($minor), 'counted in the month it was booked in'];
            }
            foreach ($of['accounts'] as $account => $sum) {
                $rows[] = ['Account: '.Accounts::NAMES[$account], $currency, Csv::money($sum), $sum < 0 ? 'credit' : 'debit'];
            }
        }
        foreach ($figures->open($to) as $currency => $of) {
            foreach (['receive' => 'Still at the payment company', 'suppliers' => 'Still to pay to suppliers', 'partners' => 'Still to pay to partners', 'buyers' => 'Still to give back to buyers', 'tax' => 'Tax collected and not paid yet', 'stock' => 'Goods on the shelf, at what they cost'] as $key => $name) {
                $rows[] = [$name, $currency, Csv::money($of[$key]), 'on '.$to->toDateString()];
            }
        }
        foreach ($figures->cash($from, $to) as $currency => $places) {
            foreach ($places as $place => $of) {
                $rows[] = [Accounts::NAMES[$place].': came in', $currency, Csv::money($of['in']), ''];
                $rows[] = [Accounts::NAMES[$place].': went out', $currency, Csv::money($of['out']), ''];
            }
        }
        $this->audit->record('shop.books_exported', null, ['what' => 'figures', 'from' => $from->toDateString(), 'to' => $to->toDateString()]);

        return Csv::download('money-'.$from->toDateString().'-'.$to->toDateString().'.csv', $rows);
    }

    /**
     * Whether a line of the overview is complete.
     *
     * @param  array<string, mixed>  $of
     */
    public static function sure(array $of, string $key): bool
    {
        $known = self::LINES[$key][1];

        return ($known === null || $of[$known]) && ! isset($of['later'][$key]);
    }

    /**
     * Why a line of the overview cannot be said: "missing" = a cost nobody wrote down, "later" = more was booked for these days
     * after they were closed, "split" = the sales and their costs are in different currencies.
     *
     * @param  array<string, mixed>  $of
     * @return 'missing'|'later'|'split'
     */
    public static function why(array $of, string $key): string
    {
        $gaps = ['goods' => ['pieces', 'purchase'], 'selling' => ['fee', 'delivery', 'dispute'], 'running' => ['lost']];
        $parts = ['net' => [], 'goods' => ['goods'], 'gross' => ['goods'], 'selling' => ['selling'], 'contribution' => ['goods', 'selling'], 'running' => ['running'], 'profit' => ['goods', 'selling', 'running']][$key] ?? [];
        $missing = array_filter(array_intersect_key($of['unknown'], array_flip(array_merge(...array_values(array_intersect_key($gaps, array_flip($parts)))))));

        return match (true) {
            $missing !== [] => 'missing',
            $of['mixed'] !== [] && in_array($key, ['gross', 'contribution', 'profit'], true) => 'split',
            default => 'later',
        };
    }

    public function entries(Request $request): View
    {
        self::see();
        [$from, $to, $period] = ShopFiguresController::period($request);

        return view('admin.shop.books-entries', ['from' => $from, 'to' => $to, 'period' => $period, 'bookings' => $this->bookings($from, $to)->with(['lines', 'order:id,uuid'])->orderByDesc('booked_on')->orderByDesc('id')->paginate(50)->withQueryString(),
            'closed' => $this->ledger->closedUntil(), 'problems' => $request->boolean('check') ? $this->ledger->problems() : null]);
    }

    /** Every line of the books, one per account. The columns are explained in docs/SHOP.md. */
    public function entriesCsv(Request $request): StreamedResponse
    {
        self::see();
        [$from, $to] = ShopFiguresController::period($request);
        $this->audit->record('shop.books_exported', null, ['what' => 'entries', 'from' => $from->toDateString(), 'to' => $to->toDateString()]);
        $rows = function () use ($from, $to): iterable {
            yield ['Booking', 'Day in the books', 'Day it happened', 'What', 'About', 'Order', 'Takes back booking', 'Currency', 'Account', 'Account in words', 'Debit', 'Credit', 'Pieces'];
            foreach ($this->bookings($from, $to)->with(['lines', 'order:id,uuid'])->lazyById(300) as $b) {
                foreach ($b->lines as $line) {
                    yield [$b->id, $b->booked_on->toDateString(), $b->happened_on->toDateString(), $b->label(), $b->source, $b->order?->number(), $b->reverses_id, $b->currency, $line->account, Accounts::NAMES[$line->account],
                        $line->debit_minor > 0 ? Csv::money($line->debit_minor) : '', $line->credit_minor > 0 ? Csv::money($line->credit_minor) : '', $line->quantity];
                }
            }
        };

        return Csv::download('books-'.$from->toDateString().'-'.$to->toDateString().'.csv', $rows());
    }

    /** @return \Illuminate\Database\Eloquent\Builder<ShopBooking> */
    private function bookings(Carbon $from, Carbon $to): \Illuminate\Database\Eloquent\Builder
    {
        return ShopBooking::query()->where('booked_on', '>=', $from->toDateString())->where('booked_on', '<', $to->copy()->addDay()->toDateString());
    }

    public function run(Books $books): RedirectResponse
    {
        self::write();
        $done = $books->run(true);
        $this->audit->record('shop.books_run', null, $done);

        return redirect()->route('admin.shop.books')->with('message', $done['failed'] > 0 ? 'Something could not be written down. The list below shows what is missing, and the site tries again every hour.'
            : ($done['written'] === 0 ? 'Everything was in the books already.' : 'The books are up to date.'));
    }

    public function close(Request $request, Books $books): RedirectResponse
    {
        self::write();
        $data = $request->validate(['month' => ['required', 'string', 'max:7'], 'sure' => ['accepted']], ['month.*' => 'Choose a month that is over.', 'sure.*' => 'Tick the box: a closed month cannot be opened again.']);
        // What belongs into the month is written first.
        if ($books->run(true)['failed'] > 0) {
            throw ValidationException::withMessages(['month' => 'Something could not be written down, so the month stays open. Look at the overview.']);
        }
        $this->ledger->close($data['month'], $request->user());
        $this->audit->record('shop.books_closed', null, ['month' => $data['month']]);

        return redirect()->route('admin.shop.books.entries')->with('message', 'Closed. What still comes for that time is written into the next open month, with its real day beside it.');
    }

    public function profit(Request $request, Profit $profit, Margins $margins): View
    {
        self::see();
        [$from, $to, $period] = ShopFiguresController::period($request);

        return view('admin.shop.books-profit', ['from' => $from, 'to' => $to, 'period' => $period, 'products' => $profit->products($from, $to), 'orders' => array_slice($profit->orders($from, $to), 0, 100), 'warnings' => $margins->warnings(),
            'names' => Product::query()->where('type', \App\Enums\ProductType::Clothing->value)->whereNull('archived_at')->orderBy('name')->pluck('name', 'id'), 'lowest' => Setting::get('shop.margin.lowest'), 'own' => (array) Setting::get('shop.margin.products', [])]);
    }

    public function margins(Request $request): RedirectResponse
    {
        self::write();
        $rule = ['nullable', 'string', 'regex:/^(100([.,]0{1,2})?|\d{1,2}([.,]\d{1,2})?)$/'];
        $data = $request->validate(['lowest' => $rule, 'products' => ['nullable', 'array', 'max:2000'], 'products.*' => $rule], ['lowest.*' => 'Write a percentage from 0 to 100, like 20 or 12.5, or leave it empty.', 'products.*' => 'Write percentages from 0 to 100, like 20 or 12.5, or leave them empty.']);
        $part = fn (?string $typed): ?int => $typed === null || $typed === '' ? null : Money::whole(str_replace(',', '.', $typed));
        $own = array_filter(array_map($part, $data['products'] ?? []), fn (?int $p) => $p !== null);
        Setting::put('shop.margin.lowest', $part($data['lowest'] ?? null), $request->user()->id);
        Setting::put('shop.margin.products', array_intersect_key($own, Product::query()->pluck('id', 'id')->all()), $request->user()->id);
        $this->audit->record('shop.margins_changed', null, ['lowest' => $part($data['lowest'] ?? null), 'products' => count($own)]);

        return redirect()->route('admin.shop.books.profit')->with('message', 'Saved. The site warns you, and never changes a price.');
    }

    public function compare(): View
    {
        self::see();

        return view('admin.shop.books-compare', ['result' => null]);
    }

    /** The answer is shown at once: the table is not kept. */
    public function compared(Request $request, Comparison $comparison): View
    {
        self::see();
        self::on();
        $file = $request->validate(['table' => ['required', 'file', 'max:2048', 'extensions:csv,txt']], ['table.*' => 'Choose a CSV file of at most 2 MB.'])['table'];
        $lines = $comparison->read((string) file_get_contents($file->getRealPath()));
        $this->audit->record('shop.books_compared', null, ['lines' => count($lines)]);

        return view('admin.shop.books-compare', ['result' => $comparison->with($lines)]);
    }

    public static function see(): void
    {
        Gate::authorize('shop.books');
        abort_unless(Ledger::ready(), 404);
    }

    public static function write(): void
    {
        self::see();
        Gate::authorize('shop.books-write');
        self::on();
    }

    private static function on(): void
    {
        abort_unless(Books::isOn(), 409, 'The books are switched off on the Shop page.');
    }
}
