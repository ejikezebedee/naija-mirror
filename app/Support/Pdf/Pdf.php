<?php

namespace App\Support\Pdf;

/**
 * A small PDF writer for a plain paper: A4, one font, text and lines. Only the letters used are put in the file, and they can be
 * searched and copied. Every length is a whole number of hundredths of a point (a point is 1/72 inch), counted from the top left.
 */
final class Pdf
{
    public const WIDE = 59528;

    public const HIGH = 84189;

    private TrueType $font;

    /** @var list<string> */
    private array $pages = [''];

    /** @var array<int, string> letter by glyph */
    private array $used = [];

    /** @var array<string, TrueType> */
    private static array $fonts = [];

    public function __construct(string $font, private readonly string $title)
    {
        $this->font = self::$fonts[$font] ??= new TrueType($font);
    }

    public static function ourFont(): string
    {
        return dirname(__DIR__, 3).'/resources/fonts/NotoSerif-Bold.ttf';
    }

    /** Whether our font has every letter. Arabic, Chinese and pictures it has not: such a paper is printed from the browser. */
    public static function canDraw(string $text): bool
    {
        $font = self::$fonts[self::ourFont()] ??= new TrueType(self::ourFont());
        foreach (self::letters(str_replace(["\r", "\n"], '', $text)) as $letter) {
            if ($font->glyph(mb_ord($letter, 'UTF-8')) === 0) {
                return false;
            }
        }

        return true;
    }

    public function page(): void
    {
        $this->pages[] = '';
    }

    public function text(int $x, int $y, string $text, int $size): void
    {
        $glyphs = '';
        foreach (self::letters($text) as $letter) {
            $glyph = $this->font->glyph(mb_ord($letter, 'UTF-8'));
            $this->used[$glyph] ??= $letter;
            $glyphs .= sprintf('%04X', $glyph);
        }
        if ($glyphs !== '') {
            $this->pages[array_key_last($this->pages)] .= 'BT /F1 '.$size.' Tf '.self::point($x).' '.self::point(self::HIGH - $y)." Td <{$glyphs}> Tj ET\n";
        }
    }

    /** Ends at $x. */
    public function right(int $x, int $y, string $text, int $size): void
    {
        $this->text($x - $this->width($text, $size), $y, $text, $size);
    }

    public function line(int $x, int $y, int $to): void
    {
        $this->pages[array_key_last($this->pages)] .= '0.5 w '.self::point($x).' '.self::point(self::HIGH - $y).' m '.self::point($to).' '.self::point(self::HIGH - $y)." l S\n";
    }

    public function width(string $text, int $size): int
    {
        $width = 0;
        foreach (self::letters($text) as $letter) {
            $width += $this->font->width($this->font->glyph(mb_ord($letter, 'UTF-8')));
        }

        return intdiv($width * $size * 100 + $this->font->unitsPerEm - 1, $this->font->unitsPerEm);
    }

    /** @return list<string> lines that are not wider than $wide */
    public function wrap(string $text, int $size, int $wide): array
    {
        $lines = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $paragraph) {
            $line = '';
            foreach (explode(' ', $paragraph) as $word) {
                if ($line !== '' && $this->width($line.' '.$word, $size) <= $wide) {
                    $line .= ' '.$word;

                    continue;
                }
                if ($line !== '') {
                    $lines[] = $line;
                }
                $line = '';
                // A word that is longer than the line is cut.
                foreach (self::letters($word) as $letter) {
                    if ($line !== '' && $this->width($line.$letter, $size) > $wide) {
                        $lines[] = $line;
                        $line = '';
                    }
                    $line .= $letter;
                }
            }
            $lines[] = $line;
        }

        return $lines;
    }

    public function bytes(): string
    {
        ksort($this->used);
        $scale = fn (int $units): int => intdiv($units * 1000, $this->font->unitsPerEm);
        $widths = implode(' ', array_map(fn (int $glyph) => $glyph.' ['.$scale($this->font->width($glyph)).']', array_keys($this->used)));
        $box = implode(' ', array_map($scale, $this->font->box));
        $file = $this->font->subset(array_keys($this->used));
        $kids = implode(' ', array_map(fn (int $i) => (8 + 2 * $i).' 0 R', array_keys($this->pages)));
        $objects = [
            '<</Type/Catalog/Pages 2 0 R/Lang(en)/ViewerPreferences<</DisplayDocTitle true>>>>',
            '<</Type/Pages/Kids['.$kids.']/Count '.count($this->pages).'>>',
            '<</Type/Font/Subtype/Type0/BaseFont/NMPAPR+NotoSerif-Bold/Encoding/Identity-H/DescendantFonts[4 0 R]/ToUnicode 6 0 R>>',
            '<</Type/Font/Subtype/CIDFontType2/BaseFont/NMPAPR+NotoSerif-Bold/CIDSystemInfo<</Registry(Adobe)/Ordering(Identity)/Supplement 0>>/CIDToGIDMap/Identity/FontDescriptor 5 0 R/DW 600/W['.$widths.']>>',
            '<</Type/FontDescriptor/FontName/NMPAPR+NotoSerif-Bold/Flags 4/FontBBox['.$box.']/ItalicAngle 0/Ascent '.$scale($this->font->ascent).'/Descent '.$scale($this->font->descent).'/CapHeight 714/StemV 140/FontFile2 7 0 R>>',
            self::stream($this->words()),
            self::stream($file, '/Length1 '.strlen($file)),
        ];
        foreach ($this->pages as $i => $content) {
            $objects[] = '<</Type/Page/Parent 2 0 R/MediaBox[0 0 '.self::point(self::WIDE).' '.self::point(self::HIGH).']/Resources<</Font<</F1 3 0 R>>>>/Contents '.(9 + 2 * $i).' 0 R>>';
            $objects[] = self::stream($content);
        }
        $objects[] = '<</Title<FEFF'.strtoupper(bin2hex(mb_convert_encoding($this->title, 'UTF-16BE', 'UTF-8'))).'>>>';
        $out = "%PDF-1.7\n%\xE2\xE3\xCF\xD3\n";
        $places = '';
        foreach ($objects as $i => $object) {
            $places .= sprintf("%010d 00000 n \n", strlen($out));
            $out .= ($i + 1)." 0 obj\n{$object}\nendobj\n";
        }
        $count = count($objects) + 1;

        return $out."xref\n0 {$count}\n0000000000 65535 f \n{$places}trailer\n<</Size {$count}/Root 1 0 R/Info ".($count - 1)." 0 R>>\nstartxref\n".strlen($out)."\n%%EOF\n";
    }

    /** Which letter each shape stands for, so that the paper can be searched and copied. */
    private function words(): string
    {
        $map = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n/CIDSystemInfo <</Registry (Adobe) /Ordering (UCS) /Supplement 0>> def\n/CMapName /Adobe-Identity-UCS def\n/CMapType 2 def\n1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n";
        foreach (array_chunk($this->used, 100, true) as $part) {
            $map .= count($part)." beginbfchar\n";
            foreach ($part as $glyph => $letter) {
                $map .= sprintf("<%04X> <%s>\n", $glyph, strtoupper(bin2hex(mb_convert_encoding($letter, 'UTF-16BE', 'UTF-8'))));
            }
            $map .= "endbfchar\n";
        }

        return $map."endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend";
    }

    private static function stream(string $bytes, string $more = ''): string
    {
        $small = (string) gzcompress($bytes, 9);

        return '<</Length '.strlen($small).'/Filter/FlateDecode'.$more.">>\nstream\n{$small}\nendstream";
    }

    private static function point(int $hundredths): string
    {
        return ($hundredths < 0 ? '-' : '').intdiv(abs($hundredths), 100).'.'.str_pad((string) (abs($hundredths) % 100), 2, '0', STR_PAD_LEFT);
    }

    /** @return list<string> */
    private static function letters(string $text): array
    {
        return mb_str_split((string) (\Normalizer::normalize($text) ?: ''), 1, 'UTF-8');
    }
}
