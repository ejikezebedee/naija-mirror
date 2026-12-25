<?php

namespace App\Services\Shop\Suppliers;

use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reads a supplier's own table (CSV) with new numbers and costs. Their code says which of the products already written down
 * a line is about: nothing is added, an empty cell changes nothing, and one line that is not clear stops the whole table.
 * It never touches the owner's own prices or stock.
 */
final class SupplierList
{
    public const MOST_LINES = 2000;

    /** @return array{changed: int, unknown: list<string>} */
    public function run(Supplier $supplier, string $text, string $currency): array
    {
        $rows = $this->rows($text);

        return DB::transaction(function () use ($supplier, $rows, $currency): array {
            $ours = SupplierProduct::query()->where('supplier_id', $supplier->id)->whereNotNull('code')->lockForUpdate()->get()->groupBy(fn (SupplierProduct $p) => mb_strtolower((string) $p->code));
            [$changed, $unknown, $errors] = [0, [], []];
            foreach ($rows as $line => $row) {
                $code = mb_strtolower($row['code'] ?? '');
                if (! $ours->has($code)) {
                    $unknown[] = mb_substr($row['code'] ?? '', 0, 80);

                    continue;
                }
                // Which of the two is meant is not clear.
                if ($ours[$code]->pluck('code')->unique()->count() > 1) {
                    $errors[] = "Line {$line}: you wrote down two codes that differ only in capital letters: ".$ours[$code]->pluck('code')->unique()->join(' and ').'. Correct one of them first.';

                    continue;
                }
                $new = [];
                if (($has = $row['they have'] ?? '') !== '') {
                    preg_match('/^\d{1,8}$/', $has) === 1 ? $new += ['available' => (int) $has, 'checked_at' => now()] : $errors[] = "Line {$line}: “They have” is not a whole number.";
                }
                if (($cost = $row['cost'] ?? '') !== '') {
                    $plain = Money::typed($cost, $currency);
                    is_string($plain) && preg_match('/^\d{1,9}(\.\d{1,2})?$/', $plain) === 1 ? $new += ['cost_minor' => Money::minor($plain), 'currency' => $currency] : $errors[] = "Line {$line}: write the cost like 4.99, in {$currency}.";
                }
                foreach ($new === [] ? [] : $ours[$code] as $product) {
                    $product->update($new);
                    $changed++;
                }
            }
            if ($errors !== []) {
                throw ValidationException::withMessages(['list' => ['Nothing was changed.', ...array_slice($errors, 0, 20)]]);
            }

            return ['changed' => $changed, 'unknown' => $unknown];
        }, 3);
    }

    /** @return array<int, array<string, string>> by line number */
    private function rows(string $text): array
    {
        $text = (string) preg_replace('/^\xEF\xBB\xBF/', '', $text);
        if (! mb_check_encoding($text, 'UTF-8')) {
            throw self::refuse('Some letters would be lost. In Excel choose Save as, then “CSV UTF-8”.');
        }
        $file = fopen('php://temp', 'r+');
        fwrite($file, $text);
        rewind($file);
        $first = (string) strtok($text, "\r\n");
        $separator = collect([',', ';', "\t"])->sortByDesc(fn (string $s) => substr_count($first, $s))->first();
        $headings = array_map(fn (?string $h) => mb_strtolower(trim((string) $h)), fgetcsv($file, null, $separator, '"', '') ?: []);
        if (! in_array('code', $headings, true) || array_intersect(['they have', 'cost'], $headings) === []) {
            throw self::refuse('The first line must name the columns: “Code”, and “They have” or “Cost” or both.');
        }
        $rows = $seen = [];
        for ($line = 2; ($cells = fgetcsv($file, null, $separator, '"', '')) !== false; $line++) {
            if (trim(implode('', $cells)) === '') {
                continue;
            }
            if (count($cells) !== count($headings)) {
                throw self::refuse("Line {$line} has ".count($cells).' columns, but the first line names '.count($headings).'. Put a price with a comma in quotes, like "39,99". Nothing was changed.');
            }
            $row = array_map(fn (?string $cell) => trim((string) $cell), array_combine($headings, $cells));
            $code = mb_strtolower($row['code']);
            if ($code !== '' && isset($seen[$code])) {
                throw self::refuse("Line {$line}: this code is in the table twice. Nothing was changed.");
            }
            $seen[$code] = true;
            $rows[$line] = $row;
            if (count($rows) > self::MOST_LINES) {
                throw self::refuse('That is more than '.self::MOST_LINES.' lines. Split the table.');
            }
        }

        return $rows;
    }

    private static function refuse(string $message): ValidationException
    {
        return ValidationException::withMessages(['list' => $message]);
    }
}
