<?php

namespace App\Http\Controllers\Public;

use App\Models\ShopCompanyOrder;
use App\Models\ShopCompanyPerson;
use App\Models\ShopOrder;
use App\Models\ShopPriceListLine;
use App\Models\ShopQuote;
use App\Models\ShopQuoteLine;
use App\Services\Comments\CommentGuard;
use App\Services\Shop\Customers;
use App\Services\Shop\Shipping\States;
use App\Services\Shop\Shipping\Zones;
use App\Services\Shop\Wholesale\Companies;
use App\Services\Shop\Wholesale\CompanyOrders;
use App\Services\Shop\Wholesale\Pieces;
use App\Support\Cart;
use App\Support\Csv;
use App\Support\Money;
use App\Support\Shop;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Companies that buy many pieces: they ask for an account, order at the owner's prices for them, and ask for a price. */
final class ShopWholesaleController
{
    /** An order nobody paid is not part of the statement. */
    private const PAID = [ShopOrder::PAID, ShopOrder::REFUNDED];

    public function __construct(private readonly Companies $companies, private readonly CompanyOrders $orders) {}

    public function index(Request $request): Response
    {
        abort_unless(Companies::isOpen(), 404);
        $person = Companies::person($this->reader($request));
        $company = $person?->company;

        return $this->page('shop.wholesale', ['words' => Companies::words(), 'signedIn' => $this->reader($request) !== null, 'person' => $person, 'company' => $company, 'countries' => Shop::allCountries(),
            'orders' => $company?->isOpen() ? $company->orders()->with('order', 'person')->limit(50)->get() : collect(), 'quotes' => $company?->isOpen() ? $company->quotes()->with('order')->limit(50)->get() : collect(), 'people' => $company?->isOpen() ? $company->people : collect()]);
    }

    public function ask(Request $request): RedirectResponse
    {
        abort_unless(Companies::isOpen(), 404);
        $reader = $this->reader($request) ?? throw new HttpResponseException(redirect()->route('reader'));
        $line = ['string', 'max:120', 'not_regex:/[\x00-\x1F\x7F]/'];
        $data = $request->validate(['company' => ['required', ...$line], 'registration_number' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9 .\/-]+$/'], 'tax_number' => ['nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9 .\/-]+$/'],
            'street' => ['required', ...$line], 'city' => ['required', ...$line], 'region' => ['nullable', ...$line], 'postcode' => ['nullable', ...$line], 'country' => ['required', Rule::in(array_keys(Shop::allCountries()))],
            'name' => ['required', ...$line], 'email' => ['required', 'string', 'max:255', 'email:rfc,filter'], 'phone' => ['required', ...$line], 'words' => ['nullable', 'string', 'max:2000'],
        ], ['registration_number.regex' => 'A number has only letters and numbers.', 'tax_number.regex' => 'A number has only letters and numbers.', 'country.in' => 'Choose a country from the list.'], Customers::NAMES + ['company' => 'company', 'email' => 'email address', 'words' => 'message']);
        if (! hash_equals($reader, app(CommentGuard::class)->emailHash($data['email']))) {
            throw ValidationException::withMessages(['email' => 'Write the email address you signed in with.']);
        }
        $details = array_filter(array_map(fn ($value) => trim((string) $value), array_intersect_key($data, array_flip(['registration_number', 'tax_number', 'street', 'city', 'region', 'postcode', 'country', 'phone', 'words']))), fn (string $value) => $value !== '');
        if (isset($details['tax_number'])) {
            $details['tax_number'] = mb_strtoupper((string) preg_replace('/\s+/', '', $details['tax_number']));
        }
        $new = $this->companies->ask($reader, trim($data['email']), trim($data['name']), trim($data['company']), $details);

        // Without a new request the page itself says how the old one stands.
        return $new ? $this->back('We got your request.') : redirect()->route('shop.wholesale');
    }

    public function start(Request $request): Response
    {
        $person = $this->member($request);
        $products = CompanyOrders::products();
        $lines = $person->company->priceList?->lines->whereIn('product_id', $products->keys())->groupBy('product_id') ?? collect();
        $again = [];
        $before = ShopCompanyOrder::query()->with('order.items')->where('company_id', $person->company_id)->where('order_id', (int) $request->query('again'))->first();
        foreach ($before->order->items ?? [] as $item) {
            $again[$item->product_id][Pieces::key((string) $item->option)] = $item->quantity;
        }
        $kept = Customers::ready() ? app(Customers::class)->addresses($person->email_hash)->first()->address ?? [] : [];

        return $this->page('shop.wholesale-order', ['person' => $person, 'priced' => $products->only($lines->keys()->all()), 'steps' => $lines, 'others' => $products->except($lines->keys()->all()), 'again' => $again, 'address' => $kept,
            'currencies' => $this->currencies($lines->flatten()->map(fn (ShopPriceListLine $l) => $l->currency)->unique()->all()), 'least' => $person->company->priceList->least ?? []]);
    }

    public function order(Request $request): RedirectResponse
    {
        $person = $this->buyer($request);
        $data = $request->validate(Pieces::RULES + ['currency' => ['required', Rule::in(array_keys(Money::WORLD))]] + self::toRules($request), Pieces::SAYS + self::SAYS, Customers::NAMES);
        $picked = Pieces::read($data['pieces'] ?? [], CompanyOrders::products());

        return $this->toOrder($this->orders->fromList($person, $picked, $data['currency'], $this->address($data), $this->number($data), (new Cart($request->session()))->visitor(), $this->language($request)));
    }

    public function quote(Request $request): RedirectResponse
    {
        $person = $this->member($request);
        $data = $request->validate(Pieces::RULES + ['currency' => ['required', Rule::in(array_keys(Money::WORLD))], 'words' => ['nullable', 'string', 'max:2000']], Pieces::SAYS + self::SAYS);
        $picked = Pieces::read($data['pieces'] ?? [], CompanyOrders::products());
        $quote = DB::transaction(function () use ($person, $data, $picked): ShopQuote {
            $quote = ShopQuote::query()->create(['uuid' => (string) Str::uuid(), 'company_id' => $person->company_id, 'person_id' => $person->id, 'currency' => $data['currency'], 'words' => $data['words'] ?? null]);
            $quote->lines()->createMany(array_map(fn (array $one) => ['product_id' => $one['product']->id, 'name' => mb_substr($one['product']->name, 0, 200), 'option' => $one['option'], 'quantity' => $one['quantity']], $picked));

            return $quote;
        });
        $this->companies->askedForPrice($quote);

        return redirect()->route('shop.wholesale.quote', $quote->uuid)->with('message', 'We got your question. We write to you when we have looked at it.');
    }

    public function offer(Request $request, string $uuid): Response
    {
        $person = $this->member($request);
        $quote = $this->own($person, $uuid);

        return $this->page('shop.wholesale-quote', ['person' => $person, 'quote' => $quote, 'address' => Customers::ready() ? app(Customers::class)->addresses($person->email_hash)->first()->address ?? [] : [],
            'sum' => $quote->lines->contains(fn (ShopQuoteLine $l) => $l->unit_minor === null) ? null : (int) $quote->lines->sum(fn (ShopQuoteLine $l) => $l->quantity * (int) $l->unit_minor)]);
    }

    public function accept(Request $request, string $uuid): RedirectResponse
    {
        $person = $this->buyer($request);
        $quote = $this->own($person, $uuid);
        $data = $request->validate(self::toRules($request), self::SAYS, Customers::NAMES);

        return $this->toOrder($this->orders->fromQuote($person, $quote, $this->address($data), $this->number($data), (new Cart($request->session()))->visitor(), $this->language($request)));
    }

    /** What the company ordered and paid, for its own books. */
    public function statement(Request $request): StreamedResponse
    {
        $person = $this->member($request);
        $rows = $person->company->orders()->with('order', 'person')->whereHas('order', fn ($q) => $q->whereIn('status', self::PAID))->get();

        return Csv::download('naija-mirror-orders.csv', [['order', 'your_number', 'ordered_by', 'paid_on', 'currency', 'products', 'delivery', 'total', 'status'],
            ...$rows->map(fn (ShopCompanyOrder $row) => [$row->order->number(), $row->po_number, $row->person?->name, $row->order->paid_at?->toDateString(), $row->order->currency,
                Csv::money($row->order->items_minor), Csv::money($row->order->delivery_minor), Csv::money($row->order->amount_minor), $row->order->statusLabel()])]);
    }

    public function invite(Request $request): RedirectResponse
    {
        $person = $this->main($request);
        $data = $request->validate(['name' => ['required', 'string', 'max:120', 'not_regex:/[\x00-\x1F\x7F]/'], 'email' => ['required', 'string', 'max:255', 'email:rfc,filter']], [], ['email' => 'email address']);
        $hash = app(CommentGuard::class)->emailHash($data['email']);
        if ($person->company->people->count() >= Companies::PEOPLE) {
            throw ValidationException::withMessages(['email' => 'A company has '.Companies::PEOPLE.' people at most.']);
        }
        $new = ShopCompanyPerson::query()->createOrFirst(['email_hash' => $hash], ['company_id' => $person->company_id, 'email' => trim($data['email']), 'name' => trim($data['name'])]);
        if ($new->company_id !== $person->company_id) {
            throw ValidationException::withMessages(['email' => 'This person cannot be added. Contact us.']);
        }

        return $this->back($new->wasRecentlyCreated ? 'Added. Tell them to sign in on this site with that email address.' : 'This person is in your company already.');
    }

    public function allow(Request $request, int $person): RedirectResponse
    {
        $other = ShopCompanyPerson::query()->where('company_id', $this->main($request)->company_id)->where('is_main', false)->findOrFail($person);
        $other->update(['may_order' => (bool) $request->validate(['may_order' => ['required', 'boolean']])['may_order']]);

        return $this->back('Saved.');
    }

    /** The main person takes others out; everybody else can leave. */
    public function leave(Request $request, int $person): RedirectResponse
    {
        $me = $this->member($request);
        $other = ShopCompanyPerson::query()->where('company_id', $me->company_id)->findOrFail($person);
        abort_if($other->is_main || (! $me->is_main && $other->id !== $me->id), 403);
        $other->delete();

        return $this->back($other->id === $me->id ? 'You are no longer in this company.' : 'This person is no longer in your company.');
    }

    private const SAYS = ['country.in' => 'We do not deliver to this country.', 'currency.*' => 'Choose a currency.', 'po_number.*' => 'Your own number has 60 letters and numbers at most.'];

    /** @return array<string, list<mixed>> */
    private static function toRules(Request $request): array
    {
        return ['po_number' => ['nullable', 'string', 'max:60', 'not_regex:/[\x00-\x1F\x7F]/']] + Customers::rules($request->input('country'));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    private function address(array $data): array
    {
        $address = Customers::clean($data);
        if ($address['country'] === 'NG' && Zones::hasStates() && States::code($address['region']) === null) {
            throw ValidationException::withMessages(['region' => 'Write your state, for example Enugu. The delivery price depends on it.']);
        }

        return $address;
    }

    /** @param  array<string, mixed>  $data */
    private function number(array $data): ?string
    {
        $number = trim((string) ($data['po_number'] ?? ''));

        return $number === '' ? null : $number;
    }

    /** The language they read the shop in, for the emails about the order. */
    private function language(Request $request): ?string
    {
        return is_string($said = $request->input('language')) ? $said : null;
    }

    private function toOrder(ShopOrder $order): RedirectResponse
    {
        return redirect()->route('shop.order', $order->uuid);
    }

    /**
     * @param  array<int, string>  $priced
     * @return array<string, string>
     */
    private function currencies(array $priced): array
    {
        return array_intersect_key(Money::WORLD, array_flip($priced)) ?: Money::WORLD;
    }

    private function own(ShopCompanyPerson $person, string $uuid): ShopQuote
    {
        return ShopQuote::query()->with('lines', 'order', 'person')->where('company_id', $person->company_id)->where('uuid', $uuid)->firstOrFail();
    }

    private function member(Request $request): ShopCompanyPerson
    {
        $person = Companies::isOpen() ? Companies::person($this->reader($request)) : null;
        abort_unless($person?->company->isOpen() === true, 404);

        return $person;
    }

    private function buyer(Request $request): ShopCompanyPerson
    {
        $person = $this->member($request);
        abort_unless($person->may_order, 403);

        return $person;
    }

    private function main(Request $request): ShopCompanyPerson
    {
        $person = $this->member($request);
        abort_unless($person->is_main, 403);

        return $person;
    }

    private function reader(Request $request): ?string
    {
        $reader = $request->session()->get('reader_hash');

        return is_string($reader) ? $reader : null;
    }

    private function back(string $message): RedirectResponse
    {
        return redirect()->route('shop.wholesale')->with('message', $message);
    }

    /** @param  array<string, mixed>  $data */
    private function page(string $view, array $data): Response
    {
        return response()->view($view, $data)->header('Cache-Control', 'private, no-store');
    }
}
