<?php

namespace App\Services\Studio;

use RuntimeException;

/** The studio's fonts: files on our own server, used by the browser and by the printer's file alike. */
final class StudioFonts
{
    /** Both are under the SIL Open Font License. */
    public const ALL = ['serif' => 'Noto Serif', 'grotesque' => 'Bricolage Grotesque'];

    /** GD draws letters by points at 96 dots an inch: this many points make a letter of one pixel. */
    public const POINT = 0.75;

    /** @var array<string, array<int, true>> */
    private static array $letters = [];

    public static function path(string $font): string
    {
        return match ($font) {
            'serif' => resource_path('fonts/NotoSerif-Bold.ttf'),
            'grotesque' => public_path('assets/fonts/bricolage-bold.ttf'),
            default => throw new RuntimeException('Unknown font.'),
        };
    }

    /** @return list<string> letters this font would print as an empty box */
    public static function missing(string $font, string $text): array
    {
        $has = self::$letters[$font] ??= self::read(self::path($font));
        $all = mb_str_split((string) preg_replace('/\s+/u', '', $text));

        return array_values(array_unique(array_filter($all, fn (string $letter) => ! isset($has[mb_ord($letter)]))));
    }

    /**
     * @return array{0: float, 1: float, 2: float} width of a line of text with the space the font gives its letters, and
     *                                             how far it goes above and below its line, in the unit of $size
     */
    public static function measure(string $font, string $text, float $size): array
    {
        // Measured large, so rounding to whole pixels does not matter.
        $box = self::box($font, $text);
        // GD only gives the ink. How far a letter behind the text moves is the text's full width.
        $width = self::box($font, $text.'H')[2] - self::box($font, 'H')[2];

        return [$width * $size / 200, -$box[7] * $size / 200, $box[1] * $size / 200];
    }

    /** @return array<int, int> */
    private static function box(string $font, string $text): array
    {
        return imagettfbbox(200 * self::POINT, 0, self::path($font), $text) ?: throw new RuntimeException('The text could not be measured.');
    }

    /** @return array<int, true> every letter in the font's own list (its "cmap" table, formats 4 and 12) */
    private static function read(string $path): array
    {
        $data = (string) file_get_contents($path);
        $u16 = fn (int $at): int => (int) (unpack('n', $data, $at)[1] ?? 0);
        $u32 = fn (int $at): int => (int) (unpack('N', $data, $at)[1] ?? 0);
        $cmap = null;
        for ($i = 0; $i < $u16(4); $i++) {
            if (substr($data, 12 + 16 * $i, 4) === 'cmap') {
                $cmap = $u32(12 + 16 * $i + 8);
            }
        }
        if ($cmap === null) {
            throw new RuntimeException('This font has no list of letters.');
        }
        $has = [];
        for ($i = 0; $i < $u16($cmap + 2); $i++) {
            $at = $cmap + $u32($cmap + 4 + 8 * $i + 4);
            if ($u16($at) === 12) {
                for ($g = 0; $g < $u32($at + 12); $g++) {
                    for ($c = $u32($at + 16 + 12 * $g); $c <= $u32($at + 20 + 12 * $g); $c++) {
                        $has[$c] = true;
                    }
                }
            } elseif ($u16($at) === 4) {
                $double = $u16($at + 6);
                for ($s = 0; $s < $double; $s += 2) {
                    $end = $u16($at + 14 + $s);
                    $start = $u16($at + 16 + $double + $s);
                    $delta = $u16($at + 16 + 2 * $double + $s);
                    $rangeAt = $at + 16 + 3 * $double + $s;
                    $range = $u16($rangeAt);
                    for ($c = $start; $c <= $end && $c !== 0xFFFF; $c++) {
                        $glyph = $range === 0 ? $c : $u16($rangeAt + $range + 2 * ($c - $start));
                        if ($glyph !== 0 && (($glyph + $delta) & 0xFFFF) !== 0) {
                            $has[$c] = true;
                        }
                    }
                }
            }
        }

        return $has;
    }
}
