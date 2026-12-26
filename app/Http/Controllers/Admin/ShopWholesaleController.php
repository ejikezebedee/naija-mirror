<?php

namespace App\Http\Controllers\Admin;

use App\Models\Setting;
use App\Models\ShopCompany;
use App\Models\ShopPriceList;
use App\Models\ShopPriceListLine;
use App\Models\ShopQuote;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Shop\Wholesale\Companies;
use App\Services\Shop\Wholesale\CompanyOrders;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Companies that buy many pieces: who may, at which prices, and what they are offered. Every price here is typed by the owner. */
final class ShopWholesaleController
{
    private const PRICE = ['numeric', 'decimal:0,2', 'min:0.01', 'max:100000000'];

    public function __construct(private readonly AuditLogger $audit) {}

    public function index(): View
    {
        $this->allow();

        return view('admin.shop.wholesale', ['words' => Companies::words(), 'companies' => ShopCompany::query()->with('priceList')->withCount('orders')->orderByRaw("CASE WHEN status = 'asked' THEN 0 ELSE 1 END")->orderBy('name')->paginate(100),
            'quotes' => ShopQuote::query()->with('company')->whereIn('status', [ShopQuote::ASKED, ShopQuote::OFFERED])->orderByRaw("CASE WHEN status = 'asked' THEN 0 ELSE 1 END")->orderByDesc('id')->limit(100)->get(),
            'lists' => ShopPriceList::query()->withCount('lines', 'companies')->orderBy('name')->get()]);
    }

    public function words(Request $request): RedirectResponse
    {
        $this->allow();
        $words = trim((string) ($request->validate(['words' => ['nullable', 'string', 'max:3000']])['words'] ?? ''));
        Setting::put(Companies::WORDS, $words === '' ? null : $words);
        $this->audit->record('shop.company_words', 'wholesale', ['open' => $words !== '']);

        return $this->to('admin.shop.wholesale', $words === '' ? 'Saved. Companies see nothing of this now.' : 'Saved. Companies can ask now.');
    }

    public function company(ShopCompany $company): View
    {
        $this->allow();

        return view('admin.shop.company', ['company' => $company->load('people'), 'lists' => ShopPriceList::query()->orderBy('name')->pluck('name', 'id'), 'staff' => $this->staff(),
            'orders' => $company->orders()->with('order', 'person')->limit(50)->get(), 'quotes' => $company->quotes()->limit(50)->get()]);
    }

    public function decide(Request $request, ShopCompany $company): RedirectResponse
    {
        $this->allow();
        $data = $request->validate(['do' => ['required', Rule::in(['accept', 'save', 'refuse', 'close'])], 'price_list' => [Rule::requiredIf(in_array($request->input('do'), ['accept', 'save'], true)), 'nullable', 'integer', Rule::exists('shop_price_lists', 'id')],
            'manager' => ['nullable', 'integer', Rule::in($this->staff()->keys()->all())], 'answer' => ['nullable', 'string', 'max:2000'], 'note' => ['nullable', 'string', 'max:2000']],
            ['price_list.required' => 'Choose which prices this company pays.']);
        $status = ['accept' => ShopCompany::ACCEPTED, 'save' => $company->status, 'refuse' => ShopCompany::REFUSED, 'close' => ShopCompany::CLOSED][$data['do']];
        $company->update(['status' => $status, 'price_list_id' => $data['price_list'] ?? $company->price_list_id, 'manager_id' => $data['manager'] ?? null, 'answer' => $data['answer'] ?? null, 'note' => $data['note'] ?? null] + ($data['do'] === 'save' ? [] : ['answered_at' => now()]));
        $this->audit->record('shop.company', $company, ['name' => $company->name, 'did' => $data['do'], 'price_list' => $company->price_list_id]);
        $told = $data['do'] === 'save' || Companies::tell($company->people()->where('is_main', true)->first(), config('app.name').': '.$company->name,
            ['accept' => 'You can order as a company now.', 'refuse' => 'We cannot give you a company account.', 'close' => 'Your company account is closed.'][$data['do']], $company->answer, route('shop.wholesale'));

        return $this->to('admin.shop.company', 'Saved.'.($data['do'] === 'save' ? '' : ($told ? ' They got an email.' : ' The email did not leave. Write to them yourself.')), $company);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->allow();
        $list = ShopPriceList::query()->create($this->typed($request));
        $this->audit->record('shop.price_list', $list, ['name' => $list->name, 'least' => $list->least]);

        return $this->to('admin.shop.price-list', 'Saved. Now type the prices.', $list);
    }

    public function list(ShopPriceList $list): View
    {
        $this->allow();

        return view('admin.shop.price-list', ['list' => $list->load('lines.product', 'companies'), 'products' => CompanyOrders::products()->sortBy('name')->map->name]);
    }

    public function update(Request $request, ShopPriceList $list): RedirectResponse
    {
        $this->allow();
        $list->update($this->typed($request));
        $this->audit->record('shop.price_list', $list, ['name' => $list->name, 'least' => $list->least]);

        return $this->to('admin.shop.price-list', 'Saved.', $list);
    }

    public function destroy(ShopPriceList $list): RedirectResponse
    {
        $this->allow();
        if ($list->companies()->exists()) {
            throw ValidationException::withMessages(['list' => 'A company pays these prices. Give it another list first.']);
        }
        $list->delete();
        $this->audit->record('shop.price_list_deleted', $list, ['name' => $list->name]);

        return $this->to('admin.shop.wholesale', 'The price list is deleted.');
    }

    /** One price. The same product, currency and number of pieces again changes it. */
    public function price(Request $request, ShopPriceList $list): RedirectResponse
    {
        $this->allow();
        $request->merge(['price' => Money::typed($request->input('price'), (string) $request->string('currency'))]);
        $data = $request->validate(['product' => ['required', 'integer', Rule::in(CompanyOrders::products()->keys()->all())], 'currency' => ['required', Rule::in(array_keys(Money::WORLD))],
            'from_quantity' => ['required', 'integer', 'min:1', 'max:10000'], 'price' => ['required', ...self::PRICE]], ['price.*' => 'Write the price of one piece like 12.50.', 'product.*' => 'Choose a product.', 'from_quantity.*' => 'Write from how many pieces, 1 to 10000.']);
        $line = ShopPriceListLine::query()->updateOrCreate(['price_list_id' => $list->id, 'product_id' => (int) $data['product'], 'currency' => $data['currency'], 'from_quantity' => (int) $data['from_quantity']], ['unit_minor' => Money::whole((string) $data['price'])]);
        $this->audit->record('shop.price_list_price', $list, ['product' => $line->product_id, 'currency' => $line->currency, 'from' => $line->from_quantity, 'price_minor' => $line->unit_minor]);

        return $this->to('admin.shop.price-list', 'Saved.', $list);
    }

    public function drop(ShopPriceList $list, int $line): RedirectResponse
    {
        $this->allow();
        $gone = $list->lines()->findOrFail($line);
        $gone->delete();
        $this->audit->record('shop.price_list_price_deleted', $list, ['product' => $gone->product_id, 'currency' => $gone->currency, 'from' => $gone->from_quantity]);

        return $this->to('admin.shop.price-list', 'The price is deleted.', $list);
    }

    public function quote(ShopQuote $quote): View
    {
        $this->allow();

        return view('admin.shop.quote', ['quote' => $quote->load('company', 'person', 'lines', 'order')]);
    }

    public function offer(Request $request, ShopQuote $quote): RedirectResponse
    {
        $this->allow();
        $request->merge(['prices' => array_map(fn ($price) => Money::typed($price, $quote->currency), (array) $request->input('prices', []))]);
        $offers = $request->input('do') === 'offer';
        $data = $request->validate(['do' => ['required', Rule::in(['offer', 'refuse'])], 'answer' => ['nullable', 'string', 'max:2000'], 'prices' => ['array'],
            'valid_until' => [Rule::requiredIf($offers), 'nullable', 'date_format:Y-m-d', 'after_or_equal:today']] + ($offers ? $quote->lines->mapWithKeys(fn ($line) => ['prices.'.$line->id => ['required', ...self::PRICE]])->all() : []),
            ['prices.*.*' => 'Write a price for one piece on every line, like 12.50.', 'valid_until.*' => 'Choose the last day of your offer, today or later.']);
        DB::transaction(function () use ($quote, $data, $offers): void {
            $locked = ShopQuote::query()->whereKey($quote->id)->lockForUpdate()->firstOrFail();
            if ($locked->state() === ShopQuote::ORDERED) {
                throw ValidationException::withMessages(['do' => 'This offer is ordered already, so it cannot change.']);
            }
            foreach ($offers ? $locked->lines : [] as $line) {
                $line->update(['unit_minor' => Money::whole((string) $data['prices'][$line->id])]);
            }
            $locked->update(['status' => $offers ? ShopQuote::OFFERED : ShopQuote::REFUSED, 'answer' => $data['answer'] ?? null, 'valid_until' => $offers ? $data['valid_until'] : null, 'order_id' => null]);
        });
        $quote->refresh();
        $this->audit->record('shop.quote', $quote, ['number' => $quote->number(), 'did' => $data['do'], 'prices' => $quote->lines->pluck('unit_minor', 'id')->all()]);
        $told = Companies::tell($quote->person ?? $quote->company->people()->where('is_main', true)->first(), config('app.name').': '.$quote->number(), $offers ? 'We have an offer for you, until '.$quote->valid_until?->format('j F Y').'.' : 'We cannot offer this.', $quote->answer, route('shop.wholesale.quote', $quote->uuid));

        return $this->to('admin.shop.quote', 'Saved.'.($told ? ' They got an email.' : ' The email did not leave. Write to them yourself.'), $quote);
    }

    /** @return array{name: string, least: array<string, int>|null} */
    private function typed(Request $request): array
    {
        $request->merge(['least' => Money::typedAll((array) $request->input('least', []))]);
        $data = $request->validate(['name' => ['required', 'string', 'max:80', 'not_regex:/[\x00-\x1F\x7F]/'], 'least' => ['array:'.implode(',', array_keys(Money::WORLD))], 'least.*' => ['nullable', ...self::PRICE]], ['name.required' => 'Give the price list a name.', 'least.*.*' => 'Write the amount like 50.00.']);

        return ['name' => $data['name'], 'least' => CheckoutSettingsController::money($data['least'] ?? []) ?: null];
    }

    /** @return \Illuminate\Support\Collection<int, string> who can look after a company */
    private function staff(): \Illuminate\Support\Collection
    {
        return User::query()->where('is_active', true)->orderBy('name')->get()->filter(fn (User $u) => $u->canAccess('shop.customers'))->pluck('name', 'id');
    }

    private function to(string $route, string $message, mixed $of = null): RedirectResponse
    {
        return redirect()->route($route, $of === null ? [] : $of)->with('message', $message);
    }

    private function allow(): void
    {
        Gate::authorize('shop.settings');
        abort_unless(Companies::ready(), 404);
    }
}
