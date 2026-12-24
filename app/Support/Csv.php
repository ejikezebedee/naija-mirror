<?php

namespace App\Support;

use Symfony\Component\HttpFoundation\StreamedResponse;

/** A table a spreadsheet program can open. */
final class Csv
{
    /** @param  iterable<array<int, mixed>>  $rows */
    public static function download(string $name, iterable $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // tells Excel that the letters are UTF-8, so Igbo and Yoruba names stay right
            foreach ($rows as $row) {
                fputcsv($out, array_map(self::safe(...), $row), escape: '');
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    /** A cell that begins like a formula is run by spreadsheet programs, so it gets a quote in front. A plain number below zero stays. */
    public static function safe(mixed $cell): mixed
    {
        return is_string($cell) && preg_match('/^[=+@\t\r]|^-(?!\d+(\.\d+)?$)/D', $cell) ? "'".$cell : $cell;
    }

    public static function money(int $minor): string
    {
        return number_format($minor / 100, 2, '.', '');
    }
}
