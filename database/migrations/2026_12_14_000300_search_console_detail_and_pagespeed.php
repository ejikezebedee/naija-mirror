<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SEO programme, phase 12. Additive: three new tables, nothing existing changes.
 *  - search_console_queries: Search Analytics by date x query x device x country (Google leaves out rare, anonymised
 *    queries, so these totals are lower than the page totals in search_console_daily).
 *  - search_console_sitemaps: the sitemap status Search Console reports (latest read replaces the previous one).
 *  - pagespeed_results: PageSpeed Insights runs: field data (real Chrome users over 28 days, from CrUX) kept apart from
 *    lab data (one simulated load).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('search_console_queries', function (Blueprint $table) {
            $table->id();
            $table->date('date');
            $table->char('row_hash', 40);
            $table->string('query', 500);
            $table->string('device', 16);
            $table->string('country', 3);
            $table->unsignedBigInteger('clicks');
            $table->unsignedBigInteger('impressions');
            $table->decimal('ctr', 8, 6);
            $table->decimal('position', 8, 3);
            $table->timestamp('fetched_at');
            // The unique index starts with date, so it also serves lookups and deletes by date.
            $table->unique(['date', 'row_hash']);
        });

        Schema::create('search_console_sitemaps', function (Blueprint $table) {
            $table->id();
            $table->string('path', 500);
            $table->string('type', 40)->nullable();
            $table->boolean('is_index')->default(false);
            $table->boolean('is_pending')->default(false);
            $table->timestamp('last_submitted')->nullable();
            $table->timestamp('last_downloaded')->nullable();
            $table->unsignedInteger('warnings')->default(0);
            $table->unsignedInteger('errors')->default(0);
            $table->unsignedBigInteger('submitted')->default(0);
            $table->timestamp('fetched_at');
        });

        Schema::create('pagespeed_results', function (Blueprint $table) {
            $table->id();
            $table->string('url', 2000);
            $table->char('url_hash', 40);
            $table->string('strategy', 10);
            $table->string('field_scope', 10);
            $table->unsignedInteger('field_lcp_ms')->nullable();
            $table->unsignedInteger('field_inp_ms')->nullable();
            $table->decimal('field_cls', 6, 3)->nullable();
            $table->string('field_category', 20)->nullable();
            $table->unsignedTinyInteger('lab_score')->nullable();
            $table->unsignedInteger('lab_lcp_ms')->nullable();
            $table->decimal('lab_cls', 6, 3)->nullable();
            $table->unsignedInteger('lab_tbt_ms')->nullable();
            $table->timestamp('fetched_at');
            $table->index(['url_hash', 'strategy', 'fetched_at']);
        });
    }

    public function down(): void
    {
        foreach (['pagespeed_results', 'search_console_sitemaps', 'search_console_queries'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
