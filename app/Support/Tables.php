<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A release starts the new image before it migrates: pages that use a new table ask here first, so none fails meanwhile. */
final class Tables
{
    /** @var array<string, true> */
    private static array $ready = [];

    public static function ready(string $table): bool
    {
        if (isset(self::$ready[$table])) {
            return true;
        }
        if (Schema::hasTable($table)) {
            self::$ready[$table] = true;

            return true;
        }

        return false;
    }

    /** Whether something is kept in it. The privacy page tells of it as long as that is so, also when its part is off. */
    public static function hasRows(string $table): bool
    {
        return self::ready($table) && DB::table($table)->exists();
    }
}
