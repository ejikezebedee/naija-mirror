<?php

namespace App\Services\Shop\Legal;

use Illuminate\Validation\ValidationException;

/**
 * Reads a size table as the owner types it or copies it from a table of the supplier. The first line names the columns, and
 * "(cm)" or "(in)" after a name says that it is a measurement; every other column is taken as it stands (EU 48, UK 38):
 *
 *     Size; EU; UK; Chest (cm)
 *     M; 48; 38; 96-100
 */
final class SizeTable
{
    private const MOST = 12;

    private const NUMBER = '\d{1,3}(?:\.\d{1,2})?';

    /** @return array{columns: list<array{name: string, unit: 'cm'|'in'|null}>, sizes: list<array{size: string, cells: list<string>}>} */
    public static function read(string $text): array
    {
        $lines = array_values(array_filter(array_map(trim(...), preg_split('/\R/u', $text) ?: []), fn (string $line) => $line !== ''));
        if (count($lines) < 2) {
            self::wrong('Write the names of the columns in the first line, and one size on each line below it.');
        }
        $between = collect(["\t", ';', ','])->first(fn (string $sign) => str_contains($lines[0], $sign)) ?? self::wrong('Put a semicolon between the columns, like “Size; EU; Chest (cm)”.');
        $rows = array_map(fn (string $line) => array_map(trim(...), explode($between, $line)), $lines);
        $names = array_shift($rows);
        if (count($names) < 2 || count($names) > self::MOST || in_array('', $names, true) || max(array_map(mb_strlen(...), $names)) > 40) {
            self::wrong('Every column needs a short name, and there can be '.self::MOST.' columns at most.');
        }
        $columns = array_map(fn (string $name) => preg_match('/^(.+?)\s*\((cm|in|inch|inches)\)$/iu', $name, $m) === 1 ? ['name' => $m[1], 'unit' => mb_strtolower($m[2]) === 'cm' ? 'cm' : 'in'] : ['name' => $name, 'unit' => null], array_slice($names, 1));
        $sizes = [];
        foreach ($rows as $row) {
            if (count($row) !== count($names) || $row[0] === '' || mb_strlen($row[0]) > 40) {
                self::wrong('The line “'.implode($between.' ', $row).'” does not have the same number of columns as the first line.');
            }
            if (in_array($row[0], array_column($sizes, 'size'), true)) {
                self::wrong("The size “{$row[0]}” is there twice.");
            }
            $cells = [];
            foreach ($columns as $i => $column) {
                $cells[] = self::cell($row[$i + 1], $column, $row[0]);
            }
            $sizes[] = ['size' => $row[0], 'cells' => $cells];
        }

        return ['columns' => $columns, 'sizes' => array_slice($sizes, 0, 40)];
    }

    /** @param  array{name: string, unit: 'cm'|'in'|null}  $column */
    private static function cell(string $cell, array $column, string $size): string
    {
        if ($column['unit'] === null || $cell === '') {
            return mb_substr($cell, 0, 30);
        }
        $plain = str_replace([',', '–', ' '], ['.', '-', ''], $cell);

        return preg_match('/^'.self::NUMBER.'(?:-'.self::NUMBER.')?$/D', $plain) === 1 ? $plain : self::wrong("“{$cell}” is not a measurement. It stands in “{$column['name']}” of size {$size}. Write it like 52 or 96-100.");
    }

    /**
     * @param  list<array{name: string, unit: 'cm'|'in'|null}>  $columns
     * @param  list<array{size: string, cells: list<string>}>  $sizes
     */
    public static function text(array $columns, array $sizes): string
    {
        $lines = [implode('; ', ['Size', ...array_map(fn (array $c) => $c['name'].($c['unit'] === null ? '' : ' ('.$c['unit'].')'), $columns)])];
        foreach ($sizes as $row) {
            $lines[] = implode('; ', [$row['size'], ...$row['cells']]);
        }

        return implode("\n", $lines);
    }

    /**
     * The typed measurement, and the same in the other unit: ["96–100 cm", "37.8–39.4 in"].
     *
     * @return array{0: string, 1: string}|null null for an empty cell
     */
    public static function both(string $cell, string $unit): ?array
    {
        if ($cell === '') {
            return null;
        }
        $numbers = array_map(floatval(...), explode('-', $cell));
        $other = array_map(fn (float $n) => round($unit === 'cm' ? $n / 2.54 : $n * 2.54, 1), $numbers);

        return $unit === 'cm' ? [implode('–', $numbers).' cm', implode('–', $other).' in'] : [implode('–', $other).' cm', implode('–', $numbers).' in'];
    }

    private static function wrong(string $say): never
    {
        throw ValidationException::withMessages(['table' => $say]);
    }
}
