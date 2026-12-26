<?php

namespace App\Support\Pdf;

use RuntimeException;

/** Reads a TrueType font as far as a paper needs it, and makes a smaller one with only the letters used. */
final class TrueType
{
    /** What a PDF reader needs of the font. */
    private const KEEP = ['cvt ', 'fpgm', 'glyf', 'head', 'hhea', 'hmtx', 'loca', 'maxp', 'prep'];

    public readonly int $unitsPerEm;

    public readonly int $ascent;

    public readonly int $descent;

    /** @var array{int, int, int, int} */
    public readonly array $box;

    /** @var array<string, array{int, int, int}> sum, offset, length by name */
    private array $tables;

    private string $bytes;

    /** @var array<int, int> glyph by letter */
    private array $letters = [];

    /** @var list<int> */
    private array $places;

    private int $widths;

    public function __construct(string $path)
    {
        $this->bytes = (string) file_get_contents($path);
        $this->tables = self::tables($this->bytes);
        foreach (['cmap', 'glyf', 'head', 'hhea', 'hmtx', 'loca', 'maxp'] as $needed) {
            isset($this->tables[$needed]) || throw new RuntimeException("The font has no table {$needed}.");
        }
        $head = $this->table('head');
        $this->unitsPerEm = self::u16($head, 18);
        $this->box = [self::s16($head, 36), self::s16($head, 38), self::s16($head, 40), self::s16($head, 42)];
        $hhea = $this->table('hhea');
        [$this->ascent, $this->descent, $this->widths] = [self::s16($hhea, 4), self::s16($hhea, 6), self::u16($hhea, 34)];
        $count = self::u16($this->table('maxp'), 4) + 1;
        $loca = $this->table('loca');
        $this->places = self::u16($head, 50) === 1 ? array_values((array) unpack('N'.$count, $loca)) : array_map(fn (int $half) => $half * 2, array_values((array) unpack('n'.$count, $loca)));
        $this->readLetters($this->table('cmap'));
    }

    /** @return array<string, array{int, int, int}> sum, offset, length by name */
    public static function tables(string $bytes): array
    {
        $tables = [];
        for ($i = 0, $n = self::u16($bytes, 4); $i < $n; $i++) {
            $at = 12 + 16 * $i;
            $tables[substr($bytes, $at, 4)] = [self::u32($bytes, $at + 4), self::u32($bytes, $at + 8), self::u32($bytes, $at + 12)];
        }

        return $tables;
    }

    /** The sum the font format uses to notice a broken table. */
    public static function sum(string $bytes): int
    {
        $sum = 0;
        foreach (str_split($bytes.str_repeat("\0", (4 - strlen($bytes) % 4) % 4), 8192) as $part) {
            $sum = ($sum + array_sum((array) unpack('N*', $part))) & 0xFFFFFFFF;
        }

        return $sum;
    }

    /** 0 when the font has no such letter. */
    public function glyph(int $letter): int
    {
        return $this->letters[$letter] ?? 0;
    }

    /** In the font's own units. */
    public function width(int $glyph): int
    {
        return self::u16($this->bytes, $this->tables['hmtx'][1] + 4 * min($glyph, $this->widths - 1));
    }

    /**
     * The same font with empty shapes in place of the letters that are not used, so every letter keeps its number.
     *
     * @param  list<int>  $glyphs
     */
    public function subset(array $glyphs): string
    {
        $keep = [0 => true];
        while ($glyphs !== []) {
            $glyph = array_pop($glyphs);
            if (! isset($keep[$glyph])) {
                $keep[$glyph] = true;
                array_push($glyphs, ...$this->parts($glyph));
            }
        }
        [$glyf, $loca] = ['', ''];
        for ($i = 0, $n = count($this->places) - 1; $i < $n; $i++) {
            $loca .= pack('N', strlen($glyf));
            if (isset($keep[$i])) {
                $shape = $this->shape($i);
                $glyf .= $shape.str_repeat("\0", (4 - strlen($shape) % 4) % 4);
            }
        }
        $new = ['glyf' => $glyf, 'loca' => $loca.pack('N', strlen($glyf))];
        // Places are written long, and the sum of the whole file comes last.
        $new['head'] = substr_replace(substr_replace($this->table('head'), pack('n', 1), 50, 2), "\0\0\0\0", 8, 4);
        $names = array_values(array_filter(self::KEEP, fn (string $name) => isset($this->tables[$name])));
        $power = strlen(decbin(count($names))) - 1;
        $file = pack('Nnnnn', 0x00010000, count($names), 16 << $power, $power, 16 * count($names) - (16 << $power));
        [$body, $at] = ['', 12 + 16 * count($names)];
        foreach ($names as $name) {
            $data = $new[$name] ?? $this->table($name);
            $file .= $name.pack('NNN', self::sum($data), $at + strlen($body), strlen($data));
            if ($name === 'head') {
                $head = $at + strlen($body);
            }
            $body .= $data.str_repeat("\0", (4 - strlen($data) % 4) % 4);
        }
        $file .= $body;

        return substr_replace($file, pack('N', (0xB1B0AFBA - self::sum($file)) & 0xFFFFFFFF), ($head ?? 0) + 8, 4);
    }

    /** @return list<int> the letters a letter is put together from, like a letter and its accent */
    private function parts(int $glyph): array
    {
        $shape = $this->shape($glyph);
        $parts = [];
        if ($shape === '' || self::s16($shape, 0) >= 0) {
            return $parts;
        }
        $at = 10;
        do {
            $flags = self::u16($shape, $at);
            $parts[] = self::u16($shape, $at + 2);
            $at += 4 + (($flags & 1) !== 0 ? 4 : 2) + (($flags & 8) !== 0 ? 2 : (($flags & 0x40) !== 0 ? 4 : (($flags & 0x80) !== 0 ? 8 : 0)));
        } while (($flags & 0x20) !== 0);

        return $parts;
    }

    private function shape(int $glyph): string
    {
        return substr($this->bytes, $this->tables['glyf'][1] + $this->places[$glyph], $this->places[$glyph + 1] - $this->places[$glyph]);
    }

    private function readLetters(string $cmap): void
    {
        $found = [];
        for ($i = 0, $n = self::u16($cmap, 2); $i < $n; $i++) {
            $found[self::u16($cmap, 4 + 8 * $i).'.'.self::u16($cmap, 6 + 8 * $i)] = self::u32($cmap, 8 + 8 * $i);
        }
        $at = $found['3.10'] ?? $found['0.4'] ?? $found['3.1'] ?? $found['0.3'] ?? throw new RuntimeException('The font has no table of letters we can read.');
        if (self::u16($cmap, $at) === 12) {
            for ($i = 0, $n = self::u32($cmap, $at + 12); $i < $n; $i++) {
                [$from, $to, $glyph] = [self::u32($cmap, $at + 16 + 12 * $i), self::u32($cmap, $at + 20 + 12 * $i), self::u32($cmap, $at + 24 + 12 * $i)];
                for ($letter = $from; $letter <= $to; $letter++) {
                    $this->letters[$letter] = $glyph + $letter - $from;
                }
            }

            return;
        }
        self::u16($cmap, $at) === 4 || throw new RuntimeException('The font has a table of letters we cannot read.');
        $size = self::u16($cmap, $at + 6);
        [$ends, $starts, $moves, $ranges] = [$at + 14, $at + 16 + $size, $at + 16 + 2 * $size, $at + 16 + 3 * $size];
        for ($i = 0; $i < $size; $i += 2) {
            [$from, $to, $move, $range] = [self::u16($cmap, $starts + $i), self::u16($cmap, $ends + $i), self::u16($cmap, $moves + $i), self::u16($cmap, $ranges + $i)];
            for ($letter = $from; $letter <= $to && $letter < 0xFFFF; $letter++) {
                $glyph = $range === 0 ? $letter : self::u16($cmap, $ranges + $i + $range + 2 * ($letter - $from));
                if ($glyph !== 0 && ($glyph = ($glyph + $move) & 0xFFFF) !== 0) {
                    $this->letters[$letter] = $glyph;
                }
            }
        }
    }

    private function table(string $name): string
    {
        return substr($this->bytes, $this->tables[$name][1], $this->tables[$name][2]);
    }

    private static function u16(string $bytes, int $at): int
    {
        return ord($bytes[$at]) << 8 | ord($bytes[$at + 1]);
    }

    private static function s16(string $bytes, int $at): int
    {
        return ($value = self::u16($bytes, $at)) >= 0x8000 ? $value - 0x10000 : $value;
    }

    private static function u32(string $bytes, int $at): int
    {
        return self::u16($bytes, $at) << 16 | self::u16($bytes, $at + 2);
    }
}
