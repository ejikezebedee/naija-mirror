<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('articles', function (Blueprint $table) {
            // 'text' = legacy plain paragraphs, 'markdown' = structured editor format (CommonMark subset).
            $table->string('body_format', 20)->default('text');
            $table->timestamp('embargo_until')->nullable();
            $table->timestamp('first_published_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamp('live_ended_at')->nullable();
            $table->unsignedInteger('word_count')->default(0);
            $table->boolean('comments_enabled')->default(false);
            $table->foreignId('lead_media_id')->nullable();
            $table->index(['kind', 'status', 'publish_at']);
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            Schema::table('articles', fn (Blueprint $table) => $table->fullText(['title', 'excerpt', 'body']));
        }

        Schema::table('article_revisions', function (Blueprint $table) {
            $table->unsignedInteger('revision')->nullable();
            $table->string('event', 40)->nullable();
            $table->index(['article_id', 'revision']);
        });

        Schema::create('article_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('article_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->char('content_hash', 64);
            $table->string('decision', 20);
            $table->text('note')->nullable();
            $table->timestamps();
            $table->index(['article_id', 'content_hash']);
        });

        Schema::create('tags', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            $table->string('slug', 100)->unique();
            $table->text('description')->nullable();
            $table->timestamps();
        });

        Schema::create('article_tag', function (Blueprint $table) {
            $table->foreignId('article_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained()->cascadeOnDelete();
            $table->primary(['article_id', 'tag_id']);
            $table->index('tag_id');
        });

        Schema::create('corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('article_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('type', 20);
            $table->text('note');
            $table->timestamp('published_at');
            $table->timestamps();
            $table->index(['article_id', 'published_at']);
        });

        Schema::create('article_sources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('article_id')->constrained()->cascadeOnDelete();
            $table->string('title', 255);
            $table->string('url', 2048)->nullable();
            $table->string('publisher', 160)->nullable();
            $table->string('source_type', 20)->default('other');
            $table->date('accessed_on')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->text('verification_note')->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('live_updates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('article_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('headline', 200)->nullable();
            $table->text('body');
            $table->boolean('pinned')->default(false);
            $table->timestamp('posted_at');
            $table->timestamps();
            $table->index(['article_id', 'posted_at']);
        });

        Schema::create('fact_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('article_id')->unique()->constrained()->cascadeOnDelete();
            $table->text('claim');
            $table->string('claimant', 160);
            $table->date('claim_date')->nullable();
            $table->string('claim_url', 2048)->nullable();
            $table->string('rating', 30);
            $table->text('rating_explanation');
            $table->foreignId('checked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
        });

        Schema::table('audit_logs', function (Blueprint $table) {
            $table->string('subject_type', 60)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('ip', 45)->nullable();
            $table->json('context')->nullable();
            $table->char('prev_hash', 64)->nullable();
            $table->char('hash', 64)->nullable();
            $table->index(['subject_type', 'subject_id']);
            $table->index('event');
        });

        // Analytics: count likely automated requests separately (heuristic, user-agent based).
        Schema::table('article_views', function (Blueprint $table) {
            $table->unsignedBigInteger('bot_views')->default(0);
        });

        // Carry legacy free-text corrections into the timeline so nothing is lost.
        $legacy = DB::table('articles')->whereNotNull('correction')->where('correction', '!=', '')->get(['id', 'user_id', 'correction', 'updated_at']);
        foreach ($legacy as $row) {
            DB::table('corrections')->insert([
                'article_id' => $row->id,
                'user_id' => $row->user_id,
                'type' => 'correction',
                'note' => $row->correction,
                'published_at' => $row->updated_at ?? now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('articles')->whereIn('status', ['published', 'scheduled'])->whereNull('first_published_at')
            ->update(['first_published_at' => DB::raw('publish_at')]);
    }

    public function down(): void
    {
        Schema::table('article_views', fn (Blueprint $table) => $table->dropColumn('bot_views'));
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropIndex(['subject_type', 'subject_id']);
            $table->dropIndex(['event']);
            $table->dropColumn(['subject_type', 'subject_id', 'ip', 'context', 'prev_hash', 'hash']);
        });
        foreach (['fact_checks', 'live_updates', 'article_sources', 'corrections', 'article_tag', 'tags', 'article_approvals'] as $name) {
            Schema::dropIfExists($name);
        }
        // On MySQL/MariaDB the composite index also serves the article_id foreign key, so the
        // key must be dropped first and recreated afterwards.
        Schema::table('article_revisions', function (Blueprint $table) {
            $table->dropForeign(['article_id']);
        });
        Schema::table('article_revisions', function (Blueprint $table) {
            $table->dropIndex(['article_id', 'revision']);
            $table->dropColumn(['revision', 'event']);
        });
        Schema::table('article_revisions', function (Blueprint $table) {
            $table->foreign('article_id')->references('id')->on('articles')->cascadeOnDelete();
        });
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            Schema::table('articles', fn (Blueprint $table) => $table->dropFullText(['title', 'excerpt', 'body']));
        }
        Schema::table('articles', function (Blueprint $table) {
            $table->dropIndex(['kind', 'status', 'publish_at']);
            $table->dropColumn([
                'body_format', 'embargo_until', 'first_published_at', 'archived_at', 'live_ended_at',
                'word_count', 'comments_enabled', 'lead_media_id',
            ]);
        });
    }
};
