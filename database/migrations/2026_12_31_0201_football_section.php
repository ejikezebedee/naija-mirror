<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Transfer Mirror (/football): one section below Sport, and what a story there may say about itself: its format, how far
 * a transfer is, and the facts of the deal. It only adds, every column may stay empty, and it can run again: a section
 * that exists is left as it is, and without a Sport section none is made. down() removes only what no story uses.
 */
return new class extends Migration
{
    private const SLUG = 'transfer-mirror';

    private const DESCRIPTION = 'Football transfers, African players abroad and the business behind the game.';

    private const COLUMNS = ['football_format', 'transfer_status', 'transfer_deal'];

    public function up(): void
    {
        $missing = array_filter(self::COLUMNS, fn (string $column) => ! Schema::hasColumn('articles', $column));
        if ($missing !== []) {
            Schema::table('articles', function (Blueprint $table) use ($missing) {
                foreach ($missing as $column) {
                    ($column === 'transfer_deal' ? $table->text($column) : $table->string($column, 40))->nullable();
                }
            });
        }
        $sport = DB::table('categories')->where('slug', 'sports')->value('id');
        if ($sport !== null && ! DB::table('categories')->where('slug', self::SLUG)->exists()) {
            DB::table('categories')->insert(['name' => 'Transfer Mirror', 'slug' => self::SLUG, 'parent_id' => $sport, 'description' => self::DESCRIPTION,
                'position' => 1 + (int) DB::table('categories')->where('parent_id', $sport)->max('position'), 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        $id = DB::table('categories')->where('slug', self::SLUG)->where('description', self::DESCRIPTION)->value('id');
        if ($id !== null && ! DB::table('articles')->where('category_id', $id)->exists() && ! DB::table('categories')->where('parent_id', $id)->exists()) {
            DB::table('categories')->where('id', $id)->delete();
        }
        $there = array_values(array_filter(self::COLUMNS, fn (string $column) => Schema::hasColumn('articles', $column)));
        $used = array_filter($there, fn (string $column) => DB::table('articles')->whereNotNull($column)->exists());
        if ($there !== [] && $used === []) {
            Schema::table('articles', fn (Blueprint $table) => $table->dropColumn($there));
        }
    }
};
