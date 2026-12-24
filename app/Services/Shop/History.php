<?php

namespace App\Services\Shop;

use Illuminate\Database\ConcurrencyErrorDetector;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Writes the shop's histories. What they describe matters more: a payment, a receipt or a save never fails because of them. */
final class History
{
    public static function write(callable $write): void
    {
        $inside = DB::transactionLevel() > 0;
        try {
            // Inside a transaction this is a savepoint: only the history is undone.
            DB::transaction(fn () => $write());
        } catch (Throwable $e) {
            // After a deadlock the database has already undone everything, so the caller must hear of it.
            if ($inside && (new ConcurrencyErrorDetector)->causedByConcurrencyError($e)) {
                throw $e;
            }
            report($e);
        }
    }
}
