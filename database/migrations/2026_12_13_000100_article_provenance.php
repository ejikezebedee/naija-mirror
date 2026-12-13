<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Audit brief of 2026-12-13, P0 item 2: where a story's copy came from (our own reporting, or a named news agency or
 * partner), for its one reader label. Both nullable: every existing story keeps the label it had (none).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('articles', function (Blueprint $table) {
            $table->string('provenance', 20)->nullable()->after('ai_generated');
            $table->string('provenance_source', 160)->nullable()->after('provenance');
        });
    }

    public function down(): void
    {
        Schema::table('articles', function (Blueprint $table) {
            $table->dropColumn(['provenance', 'provenance_source']);
        });
    }
};
