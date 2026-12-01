<?php

namespace App\Services\Data;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Reads an uploaded CSV into a header and rows. Accepts comma, semicolon or tab separated files in UTF-8 (with or
 * without a byte-order mark) or Windows-1252 (what older Excel versions save). Limits keep a dataset small enough
 * to store and draw quickly.
 */
class CsvImporter
{
    public const MAX_BYTES = 2 * 1024 * 1024;

    public const MAX_ROWS = 5000;

    public const MAX_COLUMNS = 30;

    public const MAX_CELL = 500;

    /** @return array{columns: list<string>, rows: list<list<string>>, decimal_comma: bool} */
    public function import(UploadedFile $file): array
    {
        $size = (int) $file->getSize();
        if ($size <= 0 || $size > self::MAX_BYTES) {
            $this->fail('The CSV file must be between 1 byte and 2 MB.');
        }

        return $this->parse((string) file_get_contents((string) $file->getRealPath()));
    }

    /**
     * A semicolon-separated file is taken to use decimal commas (how European-locale spreadsheets save CSV);
     * the newsroom can change that on the dataset.
     *
     * @return array{columns: list<string>, rows: list<list<string>>, decimal_comma: bool}
     */
    public function parse(string $text): array
    {
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        }
        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = (string) mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }
        if (str_contains($text, "\0")) {
            $this->fail('This does not look like a CSV text file.');
        }

        $firstLine = strtok($text, "\n") ?: '';
        $counts = [',' => substr_count($firstLine, ','), ';' => substr_count($firstLine, ';'), "\t" => substr_count($firstLine, "\t")];
        arsort($counts);
        $delimiter = (string) array_key_first($counts);

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $text);
        rewind($stream);

        $columns = null;
        $rows = [];
        while (($record = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            $cells = array_map(fn ($c) => trim((string) $c), $record);
            if (implode('', $cells) === '') {
                continue;
            }
            if ($columns === null) {
                if (count($cells) < 2) {
                    $this->fail('The first row must name at least two columns (for example "State" and "Population").');
                }
                if (count($cells) > self::MAX_COLUMNS) {
                    $this->fail('A dataset can have at most '.self::MAX_COLUMNS.' columns.');
                }
                $columns = array_map(fn ($c, $i) => $c === '' ? 'Column '.($i + 1) : mb_substr($c, 0, 100), $cells, array_keys($cells));
                continue;
            }
            if (count($rows) >= self::MAX_ROWS) {
                fclose($stream);
                $this->fail('A dataset can have at most '.number_format(self::MAX_ROWS).' rows.');
            }
            $line = count($rows) + 2;
            if (implode('', array_slice($cells, count($columns))) !== '') {
                fclose($stream);
                $this->fail('Row '.$line.' has more values than there are column names. Check that every value containing a separator is in quotes.');
            }
            foreach ($cells as $cell) {
                if (mb_strlen($cell) > self::MAX_CELL) {
                    fclose($stream);
                    $this->fail('Row '.$line.' has a value longer than '.self::MAX_CELL.' characters. Datasets hold figures and short labels, not long text.');
                }
            }
            $rows[] = array_slice(array_pad($cells, count($columns), ''), 0, count($columns));
        }
        fclose($stream);

        if ($columns === null || $rows === []) {
            $this->fail('The CSV needs a header row and at least one row of data.');
        }

        return ['columns' => $columns, 'rows' => $rows, 'decimal_comma' => $delimiter === ';'];
    }

    /** A cell made safe to open in a spreadsheet: text that would start a formula gets a leading apostrophe. */
    public static function safeCell(string $cell): string
    {
        if ($cell !== '' && (in_array($cell[0], ['=', '+', '@', "\t", "\r"], true) || ($cell[0] === '-' && ! is_numeric($cell)))) {
            return "'".$cell;
        }

        return $cell;
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['csv' => $message]);
    }
}
