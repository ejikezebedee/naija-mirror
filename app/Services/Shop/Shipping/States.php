<?php

namespace App\Services\Shop\Shipping;

/** The states of Nigeria, so "Lagos", "lagos state" and "LAGOS" are one place. */
final class States
{
    public const ALL = ['AB' => 'Abia', 'AD' => 'Adamawa', 'AK' => 'Akwa Ibom', 'AN' => 'Anambra', 'BA' => 'Bauchi', 'BY' => 'Bayelsa', 'BE' => 'Benue', 'BO' => 'Borno', 'CR' => 'Cross River', 'DE' => 'Delta',
        'EB' => 'Ebonyi', 'ED' => 'Edo', 'EK' => 'Ekiti', 'EN' => 'Enugu', 'FC' => 'Abuja (FCT)', 'GO' => 'Gombe', 'IM' => 'Imo', 'JI' => 'Jigawa', 'KD' => 'Kaduna', 'KN' => 'Kano', 'KT' => 'Katsina', 'KE' => 'Kebbi',
        'KO' => 'Kogi', 'KW' => 'Kwara', 'LA' => 'Lagos', 'NA' => 'Nasarawa', 'NI' => 'Niger', 'OG' => 'Ogun', 'ON' => 'Ondo', 'OS' => 'Osun', 'OY' => 'Oyo', 'PL' => 'Plateau', 'RI' => 'Rivers', 'SO' => 'Sokoto',
        'TA' => 'Taraba', 'YO' => 'Yobe', 'ZA' => 'Zamfara'];

    private const ALSO = ['fct' => 'FC', 'abuja' => 'FC', 'federalcapitalterritory' => 'FC', 'abujafederalcapitalterritory' => 'FC', 'nassarawa' => 'NA'];

    /** Its code, or null when nobody can tell which state is meant. */
    public static function code(?string $typed): ?string
    {
        $plain = self::plain((string) $typed);
        foreach (self::ALL as $code => $name) {
            if (self::plain($name) === $plain) {
                return $code;
            }
        }

        return self::ALSO[$plain] ?? null;
    }

    private static function plain(string $name): string
    {
        return (string) preg_replace('/state(ofnigeria)?$/', '', (string) preg_replace('/[^a-z]/', '', mb_strtolower($name)));
    }
}
