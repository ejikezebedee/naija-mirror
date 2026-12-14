<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Traceable unlinked sources (owner, 2026-12-13): a source readers see as plain text (a movement's own statement, MV-10)
 * may carry the name of the independent outlet that carried it (`outlet`, kept only when the statement is not on the
 * movement's own website) and a checked public copy readers may follow (`public_url`: an official body's, a court's, a
 * UN or an independent outlet's page carrying the same words, never a movement's website). Additive: both columns are
 * nullable, existing rows keep showing as before; down() drops them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('article_sources', function (Blueprint $table) {
            $table->string('outlet', 160)->nullable()->after('publisher');
            $table->string('public_url', 2048)->nullable()->after('url');
        });
    }

    public function down(): void
    {
        Schema::table('article_sources', function (Blueprint $table) {
            $table->dropColumn(['outlet', 'public_url']);
        });
    }
};
