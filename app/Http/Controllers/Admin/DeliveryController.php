<?php

namespace App\Http\Controllers\Admin;

use App\Models\Product;
use App\Models\ProductParcel;
use App\Models\Setting;
use App\Services\AuditLogger;
use App\Services\Shop\Shipping\Carriers;
use App\Services\Shop\Shipping\Load;
use App\Services\Shop\Shipping\States;
use App\Services\Shop\Shipping\Tracking;
use App\Support\Money;
use App\Support\Shop;
use App\Support\Tables;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Where the shop delivers and for what price, where buyers collect, and who carries the parcels. The site suggests no price and no time. */
final class DeliveryController
{
    private const MOST_ZONES = 40;

    private const PRICE = ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:100000000'];

    public function __construct(private readonly AuditLogger $audit) {}

    public function index(): View
    {
        $this->allow();
        $weighed = Tables::ready('shipment_events') ? ProductParcel::query()->whereNotNull('weight_grams')->pluck('product_id')->all() : [];

        return view('admin.shop.delivery', ['zones' => $this->zones(), 'countries' => Shop::allCountries(), 'ready' => Tables::ready('shipment_events'), 'carriers' => Carriers::closed(),
            'unweighed' => Product::query()->whereNull('archived_at')->whereNull('buy_url')->whereKeyNot($weighed)->orderBy('name')->get()->filter(fn (Product $p) => $p->isPosted())]);
    }

    public function zone(?string $zone = null): View
    {
        $this->allow();
        $one = $zone === null ? null : collect($this->zones())->firstWhere('id', $zone);
        abort_if($zone !== null && $one === null, 404);

        return view('admin.shop.delivery-zone', ['zone' => $one, 'countries' => Shop::allCountries(), 'taken' => $this->taken($zone)]);
    }

    public function store(Request $request, ?string $zone = null): RedirectResponse
    {
        $this->allow();
        $zones = $this->zones();
        abort_if($zone !== null && ! in_array($zone, array_column($zones, 'id'), true), 404);
        $filled = fn (mixed $value) => $value !== null && $value !== '';
        $methods = [];
        foreach ((array) $request->input('methods', []) as $method) {
            if (! is_array($method) || trim((string) (is_scalar($method['name'] ?? '') ? $method['name'] ?? '' : '')) === '') {
                continue;
            }
            $steps = [];
            foreach ((array) ($method['steps'] ?? []) as $step) {
                $prices = Money::typedAll((array) ($step['prices'] ?? []));
                if ($filled($step['up_to'] ?? null) || array_filter($prices, $filled) !== []) {
                    $steps[] = ['up_to' => $step['up_to'] ?? null, 'prices' => $prices];
                }
            }
            $methods[] = ['steps' => $steps, 'free_from' => Money::typedAll((array) ($method['free_from'] ?? []))] + $method;
        }
        $request->merge(['methods' => $methods]);
        $money = 'array:'.implode(',', array_keys(Money::WORLD));
        $line = ['string', 'not_regex:/[\x00-\x1F\x7F]/'];
        $data = $request->validate([
            'name' => ['required', 'max:60', ...$line], 'blocked' => ['nullable', 'boolean'],
            'countries' => ['nullable', 'array'], 'countries.*' => ['string', Rule::in(array_keys(Shop::allCountries()))], 'states' => ['nullable', 'array'], 'states.*' => ['string', Rule::in(array_keys(States::ALL))],
            'methods' => ['array', 'max:6'], 'methods.*.id' => ['nullable', 'string', 'regex:/^[a-z0-9]{1,12}$/'], 'methods.*.name' => ['required', 'max:80', ...$line], 'methods.*.days' => ['nullable', 'max:120', ...$line],
            'methods.*.free_from' => [$money], 'methods.*.free_from.*' => self::PRICE,
            'methods.*.steps' => ['required', 'array', 'max:10'], 'methods.*.steps.*.up_to' => ['nullable', function (string $at, mixed $value, Closure $fail): void {
                if (! Load::typed($value)) {
                    $fail('Write the weight in kilograms, like 0.5 or 2.');
                }
            }], 'methods.*.steps.*.prices' => [$money], 'methods.*.steps.*.prices.*' => self::PRICE,
        ], ['methods.*.steps.required' => 'Write a price for every way to deliver.', 'methods.*.steps.*.prices.*.*' => 'Write the price like 39.99.', 'methods.*.free_from.*.*' => 'Write the price like 39.99.', 'methods.max' => 'A zone has six ways to deliver at most.']);
        [$countries, $states] = [array_values(array_unique($data['countries'] ?? [])), array_values(array_unique($data['states'] ?? []))];
        $this->checkPlaces($countries, $states, $zone);
        $kept = ['id' => $zone ?? Str::lower(Str::random(8)), 'name' => trim($data['name']), 'countries' => $countries, 'states' => $states, 'blocked' => $request->boolean('blocked'),
            'methods' => array_map(fn (array $m, int $i) => ['id' => $m['id'] ?? Str::lower(Str::random(8)), 'name' => trim($m['name']), 'days' => $m['days'] ?? null, 'free_from' => CheckoutSettingsController::money($m['free_from'] ?? []),
                'steps' => $this->steps($m['steps'], $i)], $data['methods'] ?? [], array_keys($data['methods'] ?? []))];
        if ($zone === null && count($zones) >= self::MOST_ZONES) {
            throw ValidationException::withMessages(['name' => 'There are '.self::MOST_ZONES.' zones at most. Put more places into one.']);
        }
        $this->put('shop.zones', $zone === null ? [...$zones, $kept] : array_map(fn (array $old) => $old['id'] === $zone ? $kept : $old, $zones), $request);

        return redirect()->route('admin.shop.delivery')->with('message', $kept['blocked'] ? 'Saved. Buyers there cannot order parcels.' : ($kept['methods'] === [] ? 'Saved. Without a way to deliver, the usual prices count there.' : 'Saved. Buyers there see these prices now.'));
    }

    public function destroy(Request $request, string $zone): RedirectResponse
    {
        $this->allow();
        $this->put('shop.zones', array_values(array_filter($this->zones(), fn (array $old) => $old['id'] !== $zone)), $request);

        return redirect()->route('admin.shop.delivery')->with('message', 'Taken away. The usual prices count there again.');
    }

    /** Where buyers collect, who carries parcels, the address parcels come back to, and the carrier's number for large light parcels. */
    public function update(Request $request): RedirectResponse
    {
        $this->allow();
        abort_unless(Tables::ready('shipment_events'), 409);
        $named = fn (string $key) => array_values(array_filter((array) $request->input($key, []), fn ($one) => is_array($one) && filled($one['name'] ?? null)));
        $request->merge(['pickups' => array_map(fn (array $p) => ['prices' => Money::typedAll((array) ($p['prices'] ?? []))] + $p, $named('pickups')), 'carriers' => $named('carriers')]);
        $line = ['string', 'not_regex:/[\x00-\x1F\x7F]/'];
        $data = $request->validate([
            'pickups' => ['array', 'max:20'], 'pickups.*.id' => ['nullable', 'string', 'regex:/^[a-z0-9]{1,12}$/'], 'pickups.*.name' => ['required', 'max:60', ...$line], 'pickups.*.address' => ['required', 'string', 'max:300'],
            'pickups.*.country' => ['required', Rule::in(array_keys(Shop::allCountries()))], 'pickups.*.hours' => ['nullable', 'string', 'max:200'],
            'pickups.*.prices' => ['array:'.implode(',', array_keys(Money::WORLD))], 'pickups.*.prices.*' => self::PRICE,
            'carriers' => ['array', 'max:20'], 'carriers.*.id' => ['nullable', 'string', 'regex:/^[a-z0-9]{1,12}$/'], 'carriers.*.name' => ['required', 'max:80', 'distinct:ignore_case', ...$line],
            'carriers.*.pattern' => ['nullable', 'string', 'max:300', function (string $at, mixed $value, Closure $fail): void {
                if (! Tracking::isPattern((string) $value)) {
                    $fail('Copy the tracking address of this carrier, starting with https://, and write {number} where the tracking number stands.');
                }
            }],
            'sender' => ['nullable', 'string', 'max:300'], 'volume_divisor' => ['nullable', 'integer', 'min:1000', 'max:10000'],
        ], ['pickups.*.address.required' => 'Write the address of every place to collect.', 'pickups.*.country.required' => 'Choose the country of every place to collect.', 'pickups.*.prices.*.*' => 'Write the price like 39.99.', 'carriers.*.name.distinct' => 'Two carriers have the same name.'],
            ['volume_divisor' => 'number']);
        $text = fn (?string $text) => trim(str_replace("\r\n", "\n", (string) $text)) ?: null;
        $values = [
            'shop.pickups' => array_map(fn (array $p) => ['id' => $p['id'] ?? Str::lower(Str::random(8)), 'name' => trim($p['name']), 'country' => $p['country'], 'address' => (string) $text($p['address']), 'hours' => $text($p['hours'] ?? null),
                'prices' => CheckoutSettingsController::money($p['prices'] ?? [])], $data['pickups'] ?? []),
            'shop.carriers' => array_map(fn (array $c) => ['id' => $c['id'] ?? Str::lower(Str::random(8)), 'name' => trim($c['name']), 'pattern' => $c['pattern'] ?? null], $data['carriers'] ?? []),
            'shop.sender' => $text($data['sender'] ?? null),
            'shop.volume_divisor' => isset($data['volume_divisor']) ? (int) $data['volume_divisor'] : null,
        ];
        foreach ($values as $key => $value) {
            $this->put($key, $value, $request);
        }

        return redirect()->route('admin.shop.delivery')->with('message', 'Saved.');
    }

    /**
     * @param  list<string>  $countries
     * @param  list<string>  $states
     */
    private function checkPlaces(array $countries, array $states, ?string $zone): void
    {
        $taken = $this->taken($zone);
        $twice = array_merge(array_intersect_key(Shop::allCountries(), array_flip($countries), $taken), array_intersect_key(States::ALL, array_flip($states), $taken['states'] ?? []));
        $problem = match (true) {
            $countries === [] && $states === [] => 'Choose at least one country, or a state of Nigeria.',
            $countries !== [] && $states !== [] => 'A zone has countries or states of Nigeria, not both. Make two zones.',
            count($countries) > 1 && in_array('NG', $countries, true) => 'Nigeria needs a zone of its own. Make two zones.',
            $twice !== [] => implode(', ', $twice).' '.(count($twice) === 1 ? 'is' : 'are').' in another zone already.',
            default => null,
        };
        if ($problem !== null) {
            throw ValidationException::withMessages(['countries' => $problem]);
        }
    }

    /**
     * What other zones have already: country code or, under "states", state code => the zone's name.
     *
     * @return array<string, mixed>
     */
    private function taken(?string $except): array
    {
        $taken = ['states' => []];
        foreach ($this->zones() as $zone) {
            if ($zone['id'] !== $except) {
                $taken = array_merge($taken, array_fill_keys($zone['countries'], $zone['name']));
                $taken['states'] += array_fill_keys($zone['states'], $zone['name']);
            }
        }

        return $taken;
    }

    /**
     * @param  list<array{up_to: mixed, prices?: array<string, mixed>}>  $steps
     * @return list<array{up_to: int|null, prices: array<string, int>}> the lightest first, "every other weight" last
     */
    private function steps(array $steps, int $method): array
    {
        $kept = [];
        foreach ($steps as $i => $step) {
            $grams = Load::typed($step['up_to'] ?? '');
            $prices = CheckoutSettingsController::money($step['prices'] ?? []);
            if (isset($kept[$grams ?? 'rest']) || $prices === []) {
                throw ValidationException::withMessages(["methods.{$method}.steps.{$i}.prices" => $prices === [] ? 'Write a price for this weight, or empty the line.' : 'The same weight is there twice.']);
            }
            $kept[$grams ?? 'rest'] = ['up_to' => $grams, 'prices' => $prices];
        }
        usort($kept, fn (array $a, array $b) => ($a['up_to'] ?? PHP_INT_MAX) <=> ($b['up_to'] ?? PHP_INT_MAX));

        return $kept;
    }

    /** @return list<array{id: string, name: string, countries: list<string>, states: list<string>, blocked: bool, methods: list<array<string, mixed>>}> */
    private function zones(): array
    {
        return array_values((array) Setting::get('shop.zones', []));
    }

    private function put(string $key, mixed $value, Request $request): void
    {
        if (Setting::get($key) !== $value && ! (Setting::get($key) === null && $value === [])) {
            Setting::put($key, $value, $request->user()->id);
            $this->audit->record('shop.settings_changed', null, ['settings' => [$key]]);
        }
    }

    private function allow(): void
    {
        abort_unless(Shop::keepsMore(), 404);
        Gate::authorize('shop.settings');
    }
}
