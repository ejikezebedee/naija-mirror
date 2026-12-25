<?php

namespace App\Http\Controllers\Admin;

use App\Models\Setting;
use App\Services\AuditLogger;
use App\Support\Money;
use App\Support\Shop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** What the checkout offers: more ways to deliver, free delivery, gift wrapping, the smallest order, and tax. */
final class CheckoutSettingsController
{
    private const ZONES = [Shop::HOME, Shop::ABROAD];

    public function __construct(private readonly AuditLogger $audit) {}

    public function edit(): View
    {
        $this->allow();

        return view('admin.shop.checkout', ['countries' => Shop::allCountries()]);
    }

    public function update(Request $request): RedirectResponse
    {
        $this->allow();
        $methods = array_map(fn ($m) => ['prices' => Money::typedAll((array) ($m['prices'] ?? []))] + (array) $m, array_filter((array) $request->input('methods', []), fn ($m) => is_array($m) && filled($m['name'] ?? null)));
        $tax = array_map(fn (array $t) => ['rate' => str_replace(',', '.', trim((string) ($t['rate'] ?? '')))] + $t, array_filter((array) $request->input('tax', []), fn ($t) => is_array($t) && (filled($t['country'] ?? null) || filled($t['rate'] ?? null))));
        $request->merge(['methods' => $methods, 'tax' => $tax] + collect(['free_from', 'minimum', 'wrap'])->mapWithKeys(fn (string $key) => [$key => Money::typedAll((array) $request->input($key, []))])->all());
        $money = 'array:'.implode(',', array_keys(Money::WORLD));
        $price = ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:100000000'];
        $zones = 'array:'.implode(',', self::ZONES);
        $data = $request->validate([
            'standard' => ['nullable', $zones], 'standard.*' => ['nullable', 'string', 'max:120'],
            'methods' => ['array', 'max:8'], 'methods.*.id' => ['nullable', 'string', 'regex:/^[a-z0-9]{1,12}$/'], 'methods.*.name' => ['required', 'string', 'max:80'], 'methods.*.zone' => ['required', Rule::in(self::ZONES)],
            'methods.*.days' => ['nullable', 'string', 'max:120'], 'methods.*.prices' => ['required', $money], 'methods.*.prices.*' => $price,
            'free_from' => ['nullable', $zones], 'free_from.*' => [$money], 'free_from.*.*' => $price,
            'minimum' => ['nullable', $money], 'minimum.*' => $price, 'wrap' => ['nullable', $money], 'wrap.*' => $price,
            'customs' => ['nullable', 'string', 'max:1000'],
            'tax' => ['array', 'max:60'], 'tax.*.country' => ['required', 'distinct', Rule::in(array_keys(Shop::allCountries()))], 'tax.*.rate' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:50'],
        ], ['*.*.numeric' => 'Write the price like 39.99.', '*.*.*.numeric' => 'Write the price like 39.99.', 'methods.*.prices.*.*' => 'Write the price like 39.99.', 'methods.*.prices.required' => 'Write a price for every way to deliver.',
            'tax.*.rate.*' => 'Write the rate in percent, like 7.5.', 'tax.*.country.required' => 'Choose the country of this tax rate.', 'tax.*.country.distinct' => 'A country has one tax rate.']);
        $values = [
            'shop.standard' => array_filter($data['standard'] ?? []),
            'shop.methods' => array_values(array_map(fn (array $m) => ['id' => $m['id'] ?? Str::lower(Str::random(8)), 'zone' => $m['zone'], 'name' => $m['name'], 'days' => $m['days'] ?? null, 'prices' => self::money($m['prices'])], $data['methods'] ?? [])),
            'shop.free_from' => array_filter(array_map(fn (array $prices) => self::money($prices), $data['free_from'] ?? [])),
            'shop.minimum' => self::money($data['minimum'] ?? []),
            'shop.wrap' => self::money($data['wrap'] ?? []),
            'shop.customs' => trim((string) ($data['customs'] ?? '')) ?: null,
            'shop.tax' => collect($data['tax'] ?? [])->mapWithKeys(fn (array $t) => [$t['country'] => (int) round((float) $t['rate'] * 100)])->all(),
        ];
        foreach ($values['shop.methods'] as $i => $method) {
            if ($method['prices'] === []) {
                throw \Illuminate\Validation\ValidationException::withMessages(["methods.{$i}.prices" => 'Write a price for every way to deliver.']);
            }
        }
        $changed = array_filter($values, fn ($value, $key) => (Setting::get($key) ?? ($value === null ? null : [])) !== $value, ARRAY_FILTER_USE_BOTH);
        foreach ($changed as $key => $value) {
            Setting::put($key, $value, $request->user()->id);
        }
        if ($changed !== []) {
            $this->audit->record('shop.settings_changed', null, ['settings' => array_keys($changed)]);
        }

        return redirect()->route('admin.shop.checkout')->with('message', 'Saved.');
    }

    /**
     * @param  array<string, mixed>  $prices
     * @return array<string, int> in the smallest unit, without the empty boxes
     */
    public static function money(array $prices): array
    {
        return array_map(fn ($price) => Money::minor($price), array_filter($prices, fn ($price) => $price !== null && $price !== ''));
    }

    private function allow(): void
    {
        abort_unless(Shop::keepsMore(), 404);
        Gate::authorize('shop.settings');
    }
}
