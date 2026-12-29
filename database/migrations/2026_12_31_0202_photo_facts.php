<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What the library knows about a photo besides its words: the point that must stay in view when it is cut, whether it is
 * for news only, the address of its licence and the year it was taken. It only adds, every column may stay empty, and it
 * can run again. down() removes only what no picture uses.
 */
return new class extends Migration
{
    private const COLUMNS = ['focus', 'news_only', 'licence_url', 'taken_year'];

    public function up(): void
    {
        $missing = array_filter(self::COLUMNS, fn (string $column) => ! Schema::hasColumn('media', $column));
        if ($missing === []) {
            return;
        }
        Schema::table('media', function (Blueprint $table) use ($missing) {
            foreach ($missing as $column) {
                (match ($column) {
                    'focus' => $table->string($column, 20),
                    'news_only' => $table->boolean($column),
                    'licence_url' => $table->string($column, 300),
                    'taken_year' => $table->unsignedSmallInteger($column),
                })->nullable();
            }
        });
    }

    public function down(): void
    {
        $there = array_values(array_filter(self::COLUMNS, fn (string $column) => Schema::hasColumn('media', $column)));
        $used = array_filter($there, fn (string $column) => DB::table('media')->whereNotNull($column)->exists());
        if ($there !== [] && $used === []) {
            Schema::table('media', fn (Blueprint $table) => $table->dropColumn($there));
        }
    }
};
