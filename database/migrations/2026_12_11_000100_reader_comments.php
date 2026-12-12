<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reader comments: one-level replies, moderation reasons, reports, bans and per-article closing.
 * Additive only: existing comment rows keep working (their new columns are empty). No email address or
 * network address is stored, only keyed one-way codes of them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comments', function (Blueprint $table) {
            $table->foreignId('parent_id')->nullable()->after('article_id')->constrained('comments')->cascadeOnDelete();
            $table->char('email_hash', 64)->nullable()->after('body');
            $table->char('ip_hash', 64)->nullable()->after('email_hash');
            // Wider network (IPv6 /48; same as ip_hash for IPv4): queue caps, report counting, wide bans.
            $table->char('net_hash', 64)->nullable()->after('ip_hash');
            $table->char('body_hash', 64)->nullable()->after('net_hash');
            // Why a comment waits for a moderator (first comment, links, reports ...), comma-separated.
            $table->string('held_reason', 120)->nullable()->after('status');
            $table->unsignedSmallInteger('report_count')->default(0)->after('held_reason');
            $table->index(['email_hash', 'status']);
            $table->index(['ip_hash', 'created_at']);
            $table->index(['net_hash', 'created_at']);
            $table->index(['body_hash', 'created_at']);
        });

        Schema::create('comment_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('comment_id')->constrained()->cascadeOnDelete();
            $table->string('reason', 30);
            // Keyed code of the reporter's network (IPv4 /24, IPv6 /48): one report per network per comment.
            $table->char('reporter_hash', 64)->nullable();
            // False when the report does not count towards hiding the comment (no browser check, or the
            // network sent too many reports today); moderators still see it.
            $table->boolean('counted')->default(true);
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['comment_id', 'reporter_hash']);
        });

        Schema::create('comment_bans', function (Blueprint $table) {
            $table->id();
            // email | ip | network (IPv6 /48)
            $table->string('type', 10);
            $table->char('value_hash', 64);
            $table->string('reason', 255)->nullable();
            $table->foreignId('comment_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('banned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
            $table->unique(['type', 'value_hash']);
        });

        // Per-article thread state, kept outside the articles table so that closing a discussion is not an
        // article edit (no revision, no re-approval) and the editorial write path stays untouched.
        Schema::create('comment_threads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('article_id')->unique()->constrained()->cascadeOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            // Set when a moderator reopens a discussion: overrides automatic closing by age.
            $table->timestamp('reopened_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('comment_threads');
        Schema::dropIfExists('comment_bans');
        Schema::dropIfExists('comment_reports');

        Schema::table('comments', function (Blueprint $table) {
            $table->dropIndex(['email_hash', 'status']);
            $table->dropIndex(['ip_hash', 'created_at']);
            $table->dropIndex(['net_hash', 'created_at']);
            $table->dropIndex(['body_hash', 'created_at']);
            $table->dropConstrainedForeignId('parent_id');
            $table->dropColumn(['email_hash', 'ip_hash', 'net_hash', 'body_hash', 'held_reason', 'report_count']);
        });
    }
};
