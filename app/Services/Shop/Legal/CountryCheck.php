<?php

namespace App\Services\Shop\Legal;

use App\Models\Product;
use App\Models\ProductLabel;
use App\Models\Setting;
use App\Services\Shop\Finance\Seller;
use App\Services\Shop\Returns\ReturnRules;
use App\Support\Shop;

/**
 * What is still missing here before the owner sells to a country (docs/commerce/COMPLIANCE.md). It lists facts nobody typed yet.
 * It never says that selling somewhere is allowed: only a lawyer and a tax adviser can.
 */
final class CountryCheck
{
    public const FACTS = 'shop.country_facts';

    /** Countries with the same questions stand together. */
    public const MARKETS = ['NG' => 'Nigeria', 'DE' => 'Germany', 'EU' => 'The other countries of the European Union', 'GB' => 'United Kingdom', 'US' => 'United States', 'OTHER' => 'All other countries'];

    public function __construct(private readonly Seller $seller) {}

    public static function market(string $country): string
    {
        return match (true) {
            isset(self::MARKETS[$country]) && $country !== 'EU' => $country,
            in_array($country, Markets::EU, true) => 'EU',
            default => 'OTHER',
        };
    }

    /** @return array<string, array<string, string>> the countries of each market, by code */
    public static function members(): array
    {
        $of = array_fill_keys(array_keys(self::MARKETS), []);
        foreach (Shop::allCountries() as $code => $name) {
            $of[self::market($code)][$code] = $name;
        }

        return $of;
    }

    /** @return array<string, string> what the owner wrote down for one market */
    public static function facts(string $market): array
    {
        return (array) (((array) Setting::get(self::FACTS, []))[$market] ?? []);
    }

    /** @return array<string, array{name: string, open: int, of: int, missing: list<array{0: string, 1: string|null}>}> each gap with the page where it is filled in */
    public function all(): array
    {
        $open = Shop::countries();
        $shared = $this->shared();
        $products = Product::query()->where('published', true)->where('type', 'clothing')->get()->filter->isPosted();
        if (ProductLabel::ready()) {
            $products->load('label.maker', 'label.responsible');
        }
        $all = [];
        foreach (self::members() as $market => $countries) {
            $european = in_array($market, ['DE', 'EU'], true);
            $facts = self::facts($market);
            $gaps = $shared;
            if (! isset($facts['tax'])) {
                $gaps[] = ['The name of the tax adviser who told you which tax to take there, and the day', null];
            }
            if (! isset($facts['law'])) {
                $gaps[] = ['The name of the lawyer who checked your terms, returns and products for there, and the day', null];
            }
            if ($market !== 'NG' && Shop::customs() === null) {
                $gaps[] = ['What buyers read about customs and import tax', 'admin.shop.checkout'];
            }
            if ($european) {
                $few = $products->filter(fn (Product $p) => ($p->label->countries ?? null) === null || $p->label->goesTo(array_key_first($countries)))
                    ->filter(fn (Product $p) => $p->label === null || $p->label->lacksForEu() !== [])->count();
                if ($few > 0) {
                    $gaps[] = [$few === 1 ? 'Fibres, maker or safety information of one product. Open it and choose “Labels and safety”' : 'Fibres, maker or safety information of '.$few.' products. Open each and choose “Labels and safety”', 'admin.shop'];
                }
                $gaps[] = ['The official notice about the legal guarantee, which shops in the EU must show since 27 September 2026. It is an official picture that nobody may change, and this site has no place for it yet', null];
            }
            if ($market === 'DE' && ! isset($facts['packaging'])) {
                $gaps[] = ['Your number in the German packaging register LUCID', null];
            }
            $all[$market] = ['name' => self::MARKETS[$market], 'open' => count(array_intersect_key($countries, $open)), 'of' => count($countries), 'missing' => $gaps];
        }

        return $all;
    }

    /** @return list<string> the markets where people can order now although something is missing */
    public function early(): array
    {
        return array_values(array_map(fn (array $m) => $m['name'], array_filter($this->all(), fn (array $m) => $m['open'] > 0 && $m['missing'] !== [])));
    }

    /** @return list<array{0: string, 1: string|null}> */
    private function shared(): array
    {
        $rules = ReturnRules::all();

        return array_values(array_filter([
            $this->seller->missing() !== [] ? ['Who sells: '.implode(', ', $this->seller->missing()), 'admin.shop.seller'] : null,
            Shop::terms() === null ? ['Your terms of sale', 'admin.shop.orders'] : null,
            $rules['days'] === null || $rules['address'] === null || $rules['pays'] === null ? ['Your rules for returns: how many days, who pays, and the address', 'admin.shop.returns.rules'] : null,
            (string) Setting::get('contact.privacy_email') === '' ? ['The email address for questions about personal data', null] : null,
        ]));
    }
}
