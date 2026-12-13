<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who set a source's "on a movement's own website" mark (review of 23ca2da): "staff" when a person ticked it and no rule
 * gives it; null when it follows from a rule (the newsroom's outlet or a media report's publisher names a movement, a
 * statement on a known movement website) or was never set. Staff may remove only a mark staff added. Additive and
 * nullable: existing marks count as rule marks, which can never be removed; down() drops the column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('article_sources', function (Blueprint $table) {
            $table->string('movement_mark_by', 8)->nullable()->after('on_movement_site');
        });
    }

    public function down(): void
    {
        Schema::table('article_sources', function (Blueprint $table) {
            $table->dropColumn('movement_mark_by');
        });
    }
};
