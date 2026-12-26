<?php

namespace App\Http\Controllers\Admin;

use App\Models\Setting;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use App\Services\Shop\Legal\CountryCheck;
use App\Services\Shop\Legal\Markets;
use App\Support\Shop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Where the shop sells, and what is missing for each country. A person decides; the site only counts. */
final class ShopCountryController
{
    public function __construct(private readonly AuditLogger $audit, private readonly ContentCache $cache) {}

    public function index(CountryCheck $check): View
    {
        Gate::authorize('shop.settings');

        return view('admin.shop.countries', ['markets' => $check->all(), 'closed' => Markets::shown(Shop::closed())]);
    }

    /** The countries where nobody can order, typed as names. */
    public function update(Request $request): RedirectResponse
    {
        Gate::authorize('shop.settings');
        $data = $request->validate(['countries' => ['nullable', 'string', 'max:5000']]);

        return $this->close(Markets::read((string) ($data['countries'] ?? '')), 'Saved. People there cannot order anything that is posted.');
    }

    /** One press for a whole market. */
    public function market(Request $request, string $market): RedirectResponse
    {
        Gate::authorize('shop.settings');
        abort_unless(isset(CountryCheck::MARKETS[$market]), 404);
        $data = $request->validate(['open' => ['required', Rule::in(['0', '1'])]]);
        $these = array_keys(CountryCheck::members()[$market]);

        return $this->close($data['open'] === '1' ? array_diff(Shop::closed(), $these) : [...Shop::closed(), ...$these], $data['open'] === '1' ? 'Open again, wherever you have a delivery price.' : 'Closed. Nobody there can order anything that is posted.');
    }

    /** Who checked it, and when. Written by the owner, never by the site. */
    public function facts(Request $request, string $market): RedirectResponse
    {
        Gate::authorize('shop.settings');
        abort_unless(isset(CountryCheck::MARKETS[$market]), 404);
        $rules = [];
        foreach (['tax', 'law'] as $what) {
            $rules[$what] = ['nullable', 'string', 'max:120', 'not_regex:/[\x00-\x1F\x7F]/', 'required_with:'.$what.'_on'];
            $rules[$what.'_on'] = ['nullable', 'date_format:Y-m-d', 'before_or_equal:today', 'required_with:'.$what];
        }
        $data = $request->validate($rules + ['packaging' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9 -]+$/D']],
            ['*.required_with' => 'Write the name and the day.', '*.before_or_equal' => 'The day cannot be in the future.', 'packaging.regex' => 'The number has only letters and digits.']);
        if ($market !== 'DE') {
            unset($data['packaging']);
        }
        $kept = (array) Setting::get(CountryCheck::FACTS, []);
        $kept[$market] = array_filter($data, fn (?string $value) => $value !== null && $value !== '');
        Setting::put(CountryCheck::FACTS, array_filter($kept));
        $this->audit->record('shop.country_facts', null, ['market' => $market, 'filled' => array_keys($kept[$market])]);

        return redirect()->route('admin.shop.countries')->with('message', 'Saved.');
    }

    /** @param  array<int, string>  $codes */
    private function close(array $codes, string $say): RedirectResponse
    {
        $codes = array_values(array_unique($codes));
        sort($codes);
        Setting::put(Shop::CLOSED, $codes);
        $this->audit->record('shop.countries', null, ['closed' => $codes]);
        $this->cache->bump();

        return redirect()->route('admin.shop.countries')->with('message', $say);
    }
}
