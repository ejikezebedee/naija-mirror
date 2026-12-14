<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Structured data checks typed addresses (the publisher's sameAs, profile links) against every website a story's source
 * marks as a movement's (App\Services\Seo\MovementUrlGuard). That list is read by on_movement_site; this index keeps the
 * read small. Additive only: down() drops the index.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('article_sources', function (Blueprint $table) {
            $table->index('on_movement_site', 'article_sources_on_movement_site_index');
        });
    }

    public function down(): void
    {
        Schema::table('article_sources', function (Blueprint $table) {
            $table->dropIndex('article_sources_on_movement_site_index');
        });
    }
};
