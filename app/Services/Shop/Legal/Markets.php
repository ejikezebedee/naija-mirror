<?php

namespace App\Services\Shop\Legal;

use App\Support\Shop;
use Illuminate\Validation\ValidationException;

/** Countries as groups, and as the owner types them. */
final class Markets
{
    /** The 27 members of the European Union. */
    public const EU = ['AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK'];

    private const WORDS = ['uk' => 'GB', 'great britain' => 'GB', 'england' => 'GB', 'usa' => 'US', 'america' => 'US', 'holland' => 'NL', 'uae' => 'AE', 'ivory coast' => 'CI', 'czech republic' => 'CZ', 'turkey' => 'TR'];

    /**
     * "Germany, France, EU" as codes.
     *
     * @return list<string>
     */
    public static function read(string $text, string $field = 'countries'): array
    {
        $names = array_change_key_case(array_flip(Shop::allCountries()));
        $codes = [];
        foreach (array_filter(array_map(trim(...), preg_split('/[,;\n]/u', $text) ?: []), fn (string $one) => $one !== '') as $one) {
            $plain = mb_strtolower($one);
            if (in_array($plain, ['eu', 'european union', 'the eu'], true)) {
                array_push($codes, ...self::EU);

                continue;
            }
            $codes[] = self::WORDS[$plain] ?? $names[$plain] ?? (isset(Shop::allCountries()[mb_strtoupper($one)]) ? mb_strtoupper($one) : throw ValidationException::withMessages([$field => "We do not know the country “{$one}”. Write its English name, or EU for the whole European Union."]));
        }

        return array_values(array_unique($codes));
    }

    /**
     * As people read it: all of the European Union is one name.
     *
     * @param  list<string>  $codes
     * @return array<string, string> name by code
     */
    public static function shown(array $codes): array
    {
        $all = array_diff(self::EU, $codes) === [];
        $names = array_combine($codes = array_values($all ? array_diff($codes, self::EU) : $codes), array_map(fn (string $code) => Shop::allCountries()[$code] ?? $code, $codes));
        asort($names);

        return ($all ? ['EU' => 'European Union'] : []) + $names;
    }
}
