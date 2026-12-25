<?php

namespace App\Support;

use App\Enums\ArticleKind;
use App\Models\Article;
use GdImage;
use Normalizer;
use RuntimeException;

/**
 * The link-preview card of a story without a photo: its headline, its section and the site's logo on the house
 * background, as a 1200x630 JPEG (WhatsApp, Facebook and X do not show SVG, so the section card in /cards/ cannot be
 * used). It is a link preview only: never the story's picture on the site, in structured data, sitemaps or feeds.
 *
 * Only a story that readers and search engines may both see has one (allowedFor): a draft, a scheduled, embargoed,
 * archived, retracted or noindexed story keeps the site's branded card, so its headline is not spread in a picture.
 *
 * The address carries the story's number and a fingerprint of what is drawn. A changed headline, section or design
 * therefore gives a new address, which makes the platforms fetch the new picture. ShareCardController answers only
 * the one current address of each story.
 *
 * GD draws text without shaping: a tone mark that has no ready-made letter (ẹ́, ọ̀, ị́ in Yoruba and Igbo) would land in
 * the wrong place, so those marks are placed on their letter here (draw, mark).
 */
final class ShareCard
{
    public const WIDTH = 1200;

    public const HEIGHT = 630;

    /** Raise this when the drawing changes, so that every card gets a new address. */
    private const DESIGN = 1;

    /** Drawn this many times larger and scaled down, for even letter spacing. (StoryCover draws with the same tools.) All other measures are card pixels. */
    public const SCALE = 2;

    private const MARGIN = 72;

    /** Headline sizes in pixels, largest first; the first one at which the whole headline fits is used. */
    private const SIZES = [76, 70, 64, 58, 52, 47, 42];

    private const HEADLINE_TOP = 136;

    private const HEADLINE_BOTTOM = 474;

    private const LABEL_SIZE = 30;

    private const LOGO_HEIGHT = 86;

    // The light theme of public/assets/site.css: --paper, --ink, --line, --accent.
    private const PAPER = [0xFA, 0xF8, 0xF2];

    private const INK = [0x1C, 0x20, 0x1D];

    private const LINE = [0xCF, 0xCA, 0xBF];

    private const ACCENT = [0x8B, 0x26, 0x2C];

    /**
     * What the font can draw (ShareCardTest compares this with the font file): Latin letters with every Nigerian
     * dotted, hooked and tone-marked form, combining marks, and usual punctuation and currency signs (₦). A headline
     * with anything else (Arabic script, an emoji) keeps the branded card instead of showing empty boxes.
     */
    public const DRAWABLE = '\x{20}-\x{7E}\x{A1}-\x{AC}\x{AE}-\x{24F}\x{250}-\x{2AF}\x{300}-\x{36F}\x{1E00}-\x{1E9B}\x{1EA0}-\x{1EF9}'
        .'\x{2012}-\x{2015}\x{2018}-\x{201E}\x{2020}-\x{2022}\x{2026}\x{2030}\x{2032}\x{2033}\x{2039}\x{203A}\x{20A6}\x{20AC}\x{2122}';

    /** The address of this story's card, or null when it has none. */
    public static function url(Article $article): ?string
    {
        return self::allowedFor($article)
            ? route('share-card', ['code' => ShortLink::code((int) $article->id), 'version' => self::version($article)])
            : null;
    }

    public static function allowedFor(Article $article): bool
    {
        return $article->exists && $article->isVisible() && $article->indexable
            && ! $article->corrections->contains('type', 'retraction')
            && self::headline($article) !== ''
            && preg_match('/^['.self::DRAWABLE.']+$/u', self::headline($article).self::label($article)) === 1
            && function_exists('imagettftext') && is_file(self::font());
    }

    /** Fingerprint of everything drawn on the card. */
    public static function version(Article $article): string
    {
        return substr(hash('sha256', self::DESIGN.'|'.self::label($article).'|'.self::headline($article)), 0, 12);
    }

    public static function headline(Article $article): string
    {
        return self::clean((string) $article->title);
    }

    /** The section, and the kind of story when it is not plain news, as the story lists show them ("Politics · Opinion"). */
    public static function label(Article $article): string
    {
        return self::clean($article->category->name.($article->kind === ArticleKind::News ? '' : ' · '.$article->kind->label()));
    }

    public static function font(): string
    {
        return resource_path('fonts/NotoSerif-Bold.ttf');
    }

    /** The card as JPEG bytes. */
    public static function jpeg(string $headline, string $label): string
    {
        $drawing = imagecreatetruecolor(self::WIDTH * self::SCALE, self::HEIGHT * self::SCALE);
        $image = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        $logo = imagecreatefrompng(public_path('brand/logo-480.png'));
        if ($drawing === false || $image === false || $logo === false) {
            throw new RuntimeException('The share card could not be drawn.');
        }
        self::bar($drawing, 0, 0, self::WIDTH, self::HEIGHT, self::PAPER);
        self::bar($drawing, 0, 0, self::WIDTH, 12, self::ACCENT);

        [$labelText] = self::lines($label, self::LABEL_SIZE, 1);
        self::draw($drawing, $labelText, self::MARGIN, 98, self::LABEL_SIZE, self::ACCENT);

        [$size, $lines] = self::fit($headline);
        $leading = self::leading($size);
        // The headline is centred in the space between the section and the logo.
        $top = self::HEADLINE_TOP + (self::HEADLINE_BOTTOM - self::HEADLINE_TOP - $leading * count($lines)) / 2;
        foreach ($lines as $i => $line) {
            self::draw($drawing, $line, self::MARGIN, $top + $leading * $i + $size * 1.02, $size, self::INK);
        }

        self::bar($drawing, self::MARGIN, 496, self::WIDTH - 2 * self::MARGIN, 2, self::LINE);
        imagecopyresampled($image, $drawing, 0, 0, 0, 0, self::WIDTH, self::HEIGHT, imagesx($drawing), imagesy($drawing));
        $logoWidth = (int) round(self::LOGO_HEIGHT * imagesx($logo) / imagesy($logo));
        imagecopyresampled($image, $logo, self::MARGIN, 516, 0, 0, $logoWidth, self::LOGO_HEIGHT, imagesx($logo), imagesy($logo));

        ob_start();
        $made = imagejpeg($image, null, 90);
        $bytes = (string) ob_get_clean();
        if (! $made || $bytes === '') {
            throw new RuntimeException('The share card could not be saved.');
        }

        return $bytes;
    }

    /**
     * The largest size at which the whole headline fits; a headline too long even for the smallest is cut with "…".
     *
     * @return array{int, list<string>}
     */
    public static function fit(string $headline): array
    {
        foreach (self::SIZES as $size) {
            $rows = self::rows($size);
            $lines = self::lines($headline, $size, $rows + 1);
            if (count($lines) <= $rows) {
                return [$size, self::balanced($headline, $size, count($lines))];
            }
        }
        $size = self::SIZES[count(self::SIZES) - 1];

        return [$size, self::lines($headline, $size, self::rows($size))];
    }

    /** Letters composed where a ready-made one exists; plain hyphens and spaces; nothing invisible. */
    public static function clean(string $text): string
    {
        $text = Normalizer::normalize($text, Normalizer::FORM_C) ?: '';
        $text = (string) preg_replace('/₹\s*/u', 'Rs ', $text); // the font has no rupee sign
        $text = (string) preg_replace(['/[\x{AD}\x{200B}-\x{200F}\x{2060}\x{FEFF}]/u', '/[\x{2010}\x{2011}]/u', '/[\s\p{Z}\p{Cc}]+/u'], ['', '-', ' '], $text);

        return trim($text);
    }

    private static function rows(int $size): int
    {
        return max(1, intdiv(self::HEADLINE_BOTTOM - self::HEADLINE_TOP, self::leading($size)));
    }

    private static function leading(int $size): int
    {
        return (int) round($size * 1.24);
    }

    /**
     * The text broken into at most $max lines; what does not fit is replaced by "…".
     *
     * @return list<string>
     */
    public static function lines(string $text, int $size, int $max, int $width = self::WIDTH - 2 * self::MARGIN): array
    {
        $lines = [''];
        foreach (explode(' ', $text) as $word) {
            $last = array_key_last($lines);
            $joined = ltrim($lines[$last].' '.$word);
            if (self::width($joined, $size) <= $width) {
                $lines[$last] = $joined;

                continue;
            }
            if ($lines[$last] !== '') {
                $lines[] = '';
            }
            // A single word wider than the card (a long address, letters without spaces) is broken between letters.
            foreach (self::letters($word) as $letter) {
                $last = array_key_last($lines);
                if ($lines[$last] !== '' && self::width($lines[$last].$letter, $size) > $width) {
                    $lines[] = $letter;
                } else {
                    $lines[$last] .= $letter;
                }
            }
            if (count($lines) > $max) {
                break;
            }
        }
        if (count($lines) <= $max) {
            return $lines;
        }
        $lines = array_slice($lines, 0, $max);
        $end = $lines[$max - 1];
        while ($end !== '' && self::width($end.'…', $size) > $width) {
            $cut = mb_strrpos($end, ' ');
            $end = $cut === false ? implode('', array_slice(self::letters($end), 0, -1)) : mb_substr($end, 0, $cut);
        }
        $lines[$max - 1] = rtrim($end, " ,;:-–—").'…';

        return $lines;
    }

    /**
     * The same number of lines at the narrowest measure that still allows it, so that no word is left alone at the end.
     *
     * @return list<string>
     */
    private static function balanced(string $text, int $size, int $count): array
    {
        $low = intdiv(self::WIDTH, 3);
        $high = self::WIDTH - 2 * self::MARGIN;
        while ($high - $low > 8) {
            $middle = intdiv($low + $high, 2);
            if (count(self::lines($text, $size, $count + 1, $middle)) <= $count) {
                $high = $middle;
            } else {
                $low = $middle;
            }
        }

        return self::lines($text, $size, $count, $high);
    }

    /** @return list<string> each letter with the marks that belong to it */
    private static function letters(string $text): array
    {
        preg_match_all('/\X/u', $text, $found);

        return $found[0];
    }

    /** How far the pen moves over this text: marks take no room, and a closing bar makes a last space count. */
    public static function width(string $text, int $size): float
    {
        $box = self::box(preg_replace('/\p{Mn}/u', '', $text).'|', $size);

        return $box['right'] - self::box('|', $size)['right'];
    }

    /** @param  array{int<0, 255>, int<0, 255>, int<0, 255>}  $rgb */
    public static function draw(GdImage $image, string $text, float $x, float $baseline, int $size, array $rgb): void
    {
        // Under a tone mark the i loses its own upper dot (ị́), as in print.
        $text = (string) preg_replace(['/ị(?=[\x{300}-\x{314}])/u', '/i(?=[\x{300}-\x{314}])/u'], ["ı\u{323}", 'ı'], $text);
        self::put($image, (string) preg_replace('/\p{Mn}/u', '', $text), $x, $baseline, $size, $rgb);
        $before = '';
        foreach (self::letters($text) as $letter) {
            if (preg_match('/^(.)(\p{Mn}+)$/u', $letter, $parts) === 1) {
                self::marks($image, $parts[1], $parts[2], $x + self::width($before, $size), $baseline, $size, $rgb);
            }
            $before .= $letter;
        }
    }

    /**
     * Marks centred over (or under) their letter; the font draws them at the height of a small letter.
     *
     * @param  array{int<0, 255>, int<0, 255>, int<0, 255>}  $rgb
     */
    private static function marks(GdImage $image, string $letter, string $marks, float $x, float $baseline, int $size, array $rgb): void
    {
        $base = self::box($letter, $size);
        $small = self::box('x', $size)['top'];
        $rise = min(0, $base['top'] - $small);
        foreach (mb_str_split($marks) as $mark) {
            $box = self::box($mark, $size);
            $above = $box['bottom'] < $small / 2;
            $left = $x + ($base['left'] + $base['right'] - $box['left'] - $box['right']) / 2;
            self::put($image, $mark, $left, $baseline + ($above ? $rise : 0), $size, $rgb);
            if ($above) {
                $rise -= $box['bottom'] - $box['top'] + $size / 16; // a second mark sits above the first
            }
        }
    }

    /** @param  array{int<0, 255>, int<0, 255>, int<0, 255>}  $rgb */
    private static function put(GdImage $image, string $text, float $x, float $baseline, int $size, array $rgb): void
    {
        $colour = (int) imagecolorallocate($image, ...$rgb);
        if (imagettftext($image, self::points($size), 0, (int) round($x * self::SCALE), (int) round($baseline * self::SCALE), $colour, self::font(), $text) === false) {
            throw new RuntimeException('The share card text could not be drawn.');
        }
    }

    /** @return array{left: float, top: float, right: float, bottom: float} card pixels from the pen position on the baseline */
    private static function box(string $text, int $size): array
    {
        $box = imagettfbbox(self::points($size), 0, self::font(), $text);
        if ($box === false) {
            throw new RuntimeException('The share card text could not be measured.');
        }

        return ['left' => $box[0] / self::SCALE, 'top' => $box[7] / self::SCALE, 'right' => $box[2] / self::SCALE, 'bottom' => $box[1] / self::SCALE];
    }

    /** GD takes points: 0.75 point is one pixel. */
    private static function points(int $size): float
    {
        return $size * self::SCALE * 0.75;
    }

    /** @param  array{int<0, 255>, int<0, 255>, int<0, 255>}  $rgb */
    public static function bar(GdImage $image, int $x, int $y, int $width, int $height, array $rgb): void
    {
        imagefilledrectangle($image, $x * self::SCALE, $y * self::SCALE, ($x + $width) * self::SCALE - 1, ($y + $height) * self::SCALE - 1, (int) imagecolorallocate($image, ...$rgb));
    }
}
