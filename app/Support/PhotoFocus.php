<?php

namespace App\Support;

/**
 * The point of a photo that must stay in view when it is cut to another shape: two numbers from 0 to 1, from the left and
 * from the top. Pages cut with object-position; the policy of the site forbids a style on the element, so the place is one
 * of 21 classes in each direction (public/assets/site.css). The link preview is a file of its own (cut()).
 */
final class PhotoFocus
{
    /** Width by height of the pictures on cards and in the lead. */
    private const CARD = 16 / 9;

    /** Where a face is on an upright photo when nobody said it: a little below the top. */
    private const FACE = [0.5, 0.12];

    /** The ground of the football pages, behind a picture that stands whole in a wider box (red, green, blue). */
    public const MIDNIGHT = [0x0B, 0x15, 0x40];

    /** @param  array{0: int|float, 1: int|float}  $point */
    public static function store(array $point): string
    {
        return implode(',', array_map(fn (int|float $n) => (string) round((float) $n, 3), $point));
    }

    /** @return array{0: float, 1: float}|null */
    public static function read(?string $stored): ?array
    {
        return preg_match('/^(0(?:\.\d+)?|1),(0(?:\.\d+)?|1)$/D', (string) $stored, $m) === 1 ? [(float) $m[1], (float) $m[2]] : null;
    }

    /** @param  array{0: float, 1: float}  $point */
    public static function classes(array $point, int $width, int $height): string
    {
        $shape = $width / max(1, $height);

        return 'has-focus focus-x-'.self::place($point[0], $shape, self::CARD).' focus-y-'.self::place($point[1], 1 / $shape, 1 / self::CARD).($shape < 1 ? ' is-upright' : '');
    }

    /** Upright, or so nearly square that a wide box would cut through a face. */
    public static function isUpright(int $width, int $height): bool
    {
        return $width < 1.2 * $height;
    }

    /**
     * The box of a photo on the football pages (transfer-mirror.css): its shape, and the place that a square shows of it.
     *
     * @param  array{0: float, 1: float}|null  $point
     */
    public static function box(?array $point, int $width, int $height): string
    {
        $upright = self::isUpright($width, $height);
        $point ??= $upright ? self::FACE : [0.5, 0.5];
        $shape = $width / max(1, $height);

        return ($upright ? 'tm-upright' : 'tm-wide').' tm-x-'.self::place($point[0], $shape, 1).' tm-y-'.self::place($point[1], 1 / max(0.01, $shape), 1);
    }

    /**
     * object-position says how much of what is cut off goes at the left (or top): the point comes into the middle of the
     * cut-out, as far as the picture goes. The direction that the box does not cut keeps the point itself.
     */
    private static function place(float $at, float $whole, float $shown): int
    {
        return (int) (5 * round(20 * ($whole > $shown ? min(1, max(0, ($at * $whole - $shown / 2) / ($whole - $shown))) : $at)));
    }

    /**
     * The largest part of a picture in the shape of $toWidth by $toHeight, with the point in its middle as far as it goes.
     *
     * @param  array{0: float, 1: float}  $point
     * @return array{x: int, y: int, width: int, height: int}
     */
    public static function cut(array $point, int $width, int $height, int $toWidth, int $toHeight): array
    {
        $w = min($width, (int) round($height * $toWidth / $toHeight));
        $h = min($height, (int) round($width * $toHeight / $toWidth));

        return ['x' => (int) min($width - $w, max(0, round($point[0] * $width - $w / 2))), 'y' => (int) min($height - $h, max(0, round($point[1] * $height - $h / 2))), 'width' => $w, 'height' => $h];
    }

    /**
     * Width of an upright photo in per cent of its height, down to the next step of five: the class `lead-shape-N` keeps its
     * place on a story page free before the file is there, and never makes it higher than the screen.
     */
    public static function shape(int $width, int $height): int
    {
        return intdiv(intdiv($width * 100, max(1, $height)), 5) * 5;
    }
}
