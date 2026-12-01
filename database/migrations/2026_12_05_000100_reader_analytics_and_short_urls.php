<?php

use App\Models\Article;
use App\Services\AuditLogger;
use App\Support\ArticleSlug;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 1. Short article addresses: /news/<short-slug>. Earlier slugs are kept so old links forward (301).
 * 2. First-party reader analytics: aggregate daily counters only. No cookies and no IP addresses are
 *    stored. Daily visitor counts use a hash of (random daily salt, IP, browser); the salt lives only in the
 *    cache and the hashes are deleted after two days, so visits on different days cannot be linked.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('article_slug_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('article_id')->constrained()->cascadeOnDelete();
            $table->string('slug', 220)->unique();
            $table->timestamp('created_at')->nullable();
        });

        // Short-lived uniqueness marks (one per visitor per day, per page, per read). Deleted after two days.
        Schema::create('analytics_marks', function (Blueprint $table) {
            $table->date('day');
            $table->char('mark', 40);
            $table->primary(['day', 'mark']);
        });

        // "On the site now": last page per (hashed) visitor; rows older than an hour are deleted.
        Schema::create('analytics_live', function (Blueprint $table) {
            $table->char('visitor', 40)->primary();
            $table->string('path', 255);
            $table->unsignedBigInteger('article_id')->nullable();
            $table->timestamp('seen_at')->index();
        });

        Schema::create('analytics_site_daily', function (Blueprint $table) {
            $table->date('day')->primary();
            $table->unsignedBigInteger('views')->default(0);
            $table->unsignedBigInteger('visitors')->default(0);
            $table->unsignedBigInteger('completions')->default(0);
            $table->unsignedBigInteger('bot_views')->default(0);
        });

        Schema::create('analytics_pages_daily', function (Blueprint $table) {
            $table->id();
            $table->date('day');
            $table->char('path_hash', 40);
            $table->string('path', 255);
            $table->unsignedBigInteger('article_id')->nullable();
            $table->unsignedBigInteger('views')->default(0);
            $table->unsignedBigInteger('visitors')->default(0);
            $table->unsignedBigInteger('completions')->default(0);
            $table->unique(['day', 'path_hash']);
            $table->index(['article_id', 'day']);
        });

        // Breakdowns: kind = source | device | browser | os | country. article_id 0 = whole site.
        Schema::create('analytics_dimensions_daily', function (Blueprint $table) {
            $table->id();
            $table->date('day');
            $table->unsignedBigInteger('article_id')->default(0);
            $table->string('kind', 16);
            $table->string('value', 120);
            $table->unsignedBigInteger('hits')->default(0);
            $table->unique(['day', 'article_id', 'kind', 'value'], 'analytics_dimensions_unique');
            $table->index(['kind', 'day']);
        });

        // Clicks and actions: kind = link | outbound | share | play | signup. article_id 0 = not on a story.
        Schema::create('analytics_events_daily', function (Blueprint $table) {
            $table->id();
            $table->date('day');
            $table->unsignedBigInteger('article_id')->default(0);
            $table->string('kind', 16);
            $table->string('label', 60);
            $table->char('target_hash', 40);
            $table->string('target', 255);
            $table->unsignedBigInteger('hits')->default(0);
            $table->unique(['day', 'article_id', 'kind', 'label', 'target_hash'], 'analytics_events_unique');
            $table->index(['kind', 'day']);
        });

        $this->shortenExistingSlugs();
    }

    /** Give every existing article a short slug; its old slug goes into the history so old links forward. */
    private function shortenExistingSlugs(): void
    {
        foreach (DB::table('articles')->orderBy('id')->get(['id', 'title', 'slug']) as $article) {
            $short = ArticleSlug::uniqueFor($article->title, (int) $article->id);
            if ($short === $article->slug) {
                continue;
            }
            DB::table('article_slug_history')->insert(['article_id' => $article->id, 'slug' => $article->slug, 'created_at' => now()]);
            DB::table('articles')->where('id', $article->id)->update(['slug' => $short]);
            // The audit trail is a hash chain: written through AuditLogger, never directly.
            app(AuditLogger::class)->record('article.slug_changed', Article::query()->find($article->id),
                ['from' => $article->slug, 'to' => $short, 'reason' => 'shorter addresses (migration)']);
        }
    }

    public function down(): void
    {
        // Restore each article's oldest recorded slug (its original address).
        foreach (DB::table('article_slug_history')->orderBy('id')->get() as $row) {
            if (! DB::table('article_slug_history')->where('article_id', $row->article_id)->where('id', '<', $row->id)->exists()) {
                DB::table('articles')->where('id', $row->article_id)->update(['slug' => $row->slug]);
            }
        }
        foreach (['analytics_events_daily', 'analytics_dimensions_daily', 'analytics_pages_daily', 'analytics_site_daily',
            'analytics_live', 'analytics_marks', 'article_slug_history'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
