<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The movements desk (owner decisions of 2026-12-12, docs/newsroom/COVERAGE-DECISIONS.md): the day a source was
 * published, so that a movement's statement, shown to readers as plain text ("Statement by <movement> (not linked)"),
 * carries its date. Additive: nothing existing changes; down() drops the column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('article_sources', function (Blueprint $table) {
            $table->date('published_on')->nullable()->after('accessed_on');
        });
    }

    public function down(): void
    {
        Schema::table('article_sources', function (Blueprint $table) {
            $table->dropColumn('published_on');
        });
    }
};
