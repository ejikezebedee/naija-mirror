<?php

namespace App\Support;

use RuntimeException;

/**
 * The site's own cover for a story without a photo, drawn by the server from the headline: the name of the desk stands
 * on a line and is mirrored below it. 1600x900 PNG. The same headline and desk always give the same bytes, so a cover
 * is stored once. Letters and tone marks are placed by ShareCard, which knows Igbo and Yoruba.
 */
final class StoryCover
{
    public const WIDTH = 1600;

    public const HEIGHT = 900;

    /** The licence word of these pictures in the media library (DrawnCovers::isOurs). */
    public const LICENCE = 'Own drawing of The Naija Mirror';

    /** desk => name on the cover, colour in words (alt text), ground, ink */
    public const DESKS = [
        'nigeria' => ['Nigeria', 'dark green', [0x0B, 0x4A, 0x2D], [0xD8, 0xF0, 0xC9]],
        'igbo' => ['Ndi Igbo', 'dark red', [0x5B, 0x10, 0x20], [0xF6, 0xD9, 0xA8]],
        'movements' => ['Movements', 'purple', [0x3B, 0x1D, 0x5E], [0xE6, 0xD5, 0xFF]],
        'africa' => ['Africa', 'brown', [0x7A, 0x3B, 0x06], [0xFF, 0xE3, 0xB8]],
        'world' => ['World', 'dark blue', [0x10, 0x32, 0x5C], [0xCF, 0xE6, 0xFF]],
        'football' => ['Transfer Mirror', 'midnight blue', [0x0B, 0x15, 0x40], [0x19, 0xE3, 0x6F]],
    ];

    private const NAME = 'The Naija Mirror';

    private const MARGIN = 100;

    private const SIZES = [104, 96, 88, 80, 72, 64, 56, 48];

    private const TOP = 84;

    private const BOTTOM = 590;

    private const LINE = 783;

    public static function drawable(string $headline): bool
    {
        return preg_match('/^['.ShareCard::DRAWABLE.']+$/u', ShareCard::clean($headline)) === 1;
    }

    /** What the picture looks like, for people who cannot see it. The headline itself stands beside it as text. */
    public static function alt(string $desk): string
    {
        return 'Cover of The Naija Mirror: the headline of this story in white on '.self::DESKS[$desk][1].', with the word '.self::DESKS[$desk][0].' and its reflection';
    }

    /** 150, or smaller when the word would run into the name of the site at the right of the same line. */
    public static function wordSize(string $word): int
    {
        $room = self::WIDTH - 2 * self::MARGIN - ShareCard::width(self::NAME, 34) - 40;

        return min(150, (int) floor(150 * $room / ShareCard::width($word, 150)));
    }

    public static function png(string $headline, string $desk): string
    {
        [$word, , $ground, $ink] = self::DESKS[$desk];
        $scale = ShareCard::SCALE;
        $drawing = imagecreatetruecolor(self::WIDTH * $scale, self::HEIGHT * $scale);
        $image = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        if ($drawing === false || $image === false) {
            throw new RuntimeException('The cover could not be drawn.');
        }
        ShareCard::bar($drawing, 0, 0, self::WIDTH, self::HEIGHT, $ground);

        [$size, $lines] = self::fit(ShareCard::clean($headline));
        foreach ($lines as $i => $line) {
            ShareCard::draw($drawing, $line, self::MARGIN, self::TOP + $size + $i * self::leading($size), $size, [255, 255, 255]);
        }
        ShareCard::draw($drawing, $word, self::MARGIN, self::LINE - 15, self::wordSize($word), $ink);
        self::mirror($drawing);
        ShareCard::bar($drawing, self::MARGIN, self::LINE, self::WIDTH - 2 * self::MARGIN, 3, $ink);
        ShareCard::draw($drawing, self::NAME, self::WIDTH - self::MARGIN - ShareCard::width(self::NAME, 34), self::LINE - 23, 34, [255, 255, 255]);
        imagecopyresampled($image, $drawing, 0, 0, 0, 0, self::WIDTH, self::HEIGHT, imagesx($drawing), imagesy($drawing));

        ob_start();
        $made = imagepng($image, null, 7);
        $bytes = (string) ob_get_clean();
        if (! $made || $bytes === '') {
            throw new RuntimeException('The cover could not be saved.');
        }

        return $bytes;
    }

    /** The band above the line, turned over and pale, below it. The site's name at the right is drawn afterwards. */
    private static function mirror(\GdImage $drawing): void
    {
        $scale = ShareCard::SCALE;
        [$width, $height] = [self::WIDTH * $scale, 165 * $scale];
        $band = imagecreatetruecolor($width, $height);
        if ($band === false) {
            throw new RuntimeException('The cover could not be drawn.');
        }
        imagecopy($band, $drawing, 0, 0, 0, self::LINE * $scale - $height, $width, $height);
        imageflip($band, IMG_FLIP_VERTICAL);
        $low = (int) round($height * .68);
        $small = imagescale($band, $width, $low);
        if ($small === false) {
            throw new RuntimeException('The cover could not be drawn.');
        }
        imagecopymerge($drawing, $small, 0, self::LINE * $scale + 3 * $scale, 0, 0, $width, $low, 22);
    }

    /** @return array{int, list<string>} */
    private static function fit(string $headline): array
    {
        $width = self::WIDTH - 2 * self::MARGIN;
        foreach (self::SIZES as $size) {
            $rows = intdiv(self::BOTTOM - self::TOP, self::leading($size));
            $lines = ShareCard::lines($headline, $size, $rows + 1, $width);
            if (count($lines) <= $rows) {
                return [$size, $lines];
            }
        }

        return [$size, ShareCard::lines($headline, $size, $rows, $width)];
    }

    private static function leading(int $size): int
    {
        return (int) round($size * 1.2);
    }
}
