<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a person last chose a story as the homepage lead ("Lead story on the homepage" turned on, or saved again while
 * ticked). HomePage rule 5 counts the lead's 24 hours from it, not from updated_at, which automatic writes (AI
 * corrections and re-saves, scheduled publication, review decisions) also move. Additive and nullable, no backfill: an
 * existing featured story counts from its publication until an editor saves it again. down() drops the column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('articles', function (Blueprint $table) {
            $table->timestamp('featured_at')->nullable()->after('featured');
        });
    }

    public function down(): void
    {
        Schema::table('articles', function (Blueprint $table) {
            $table->dropColumn('featured_at');
        });
    }
};
