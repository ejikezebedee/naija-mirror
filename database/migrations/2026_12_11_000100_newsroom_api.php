<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Automated newsroom API (docs/newsroom/ARCHITECTURE.md): the non-sign-in system account (users.is_system), the
 * articles.ai_generated flag, scoped API tokens (stored as sha256 hashes only), the Idempotency-Key store, candidate
 * story packages with their gate reports, and the independent verification records (gate G6).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_system')->default(false);
        });

        Schema::table('articles', function (Blueprint $table) {
            $table->boolean('ai_generated')->default(false);
        });

        Schema::create('newsroom_tokens', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80)->unique();
            $table->char('token_hash', 64)->unique();
            $table->json('scopes');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->string('last_used_ip', 45)->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('newsroom_idempotency_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('newsroom_token_id')->constrained('newsroom_tokens')->cascadeOnDelete();
            $table->string('idempotency_key', 128);
            $table->string('route', 190);
            $table->char('request_hash', 64);
            // Null while the first request with this key is still running.
            $table->unsignedSmallInteger('status_code')->nullable();
            $table->longText('response_body')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('expires_at')->index();
            $table->unique(['newsroom_token_id', 'idempotency_key'], 'newsroom_idem_token_key_unique');
        });

        Schema::create('newsroom_packages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('newsroom_token_id')->constrained('newsroom_tokens')->restrictOnDelete();
            $table->string('status', 20)->index();
            $table->char('content_hash', 64)->index();
            $table->json('payload');
            $table->json('gate_report')->nullable();
            $table->string('reason', 500)->nullable();
            $table->foreignId('article_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('published_at')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('newsroom_verifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('newsroom_package_id')->constrained('newsroom_packages')->cascadeOnDelete();
            $table->foreignId('newsroom_token_id')->constrained('newsroom_tokens')->restrictOnDelete();
            $table->string('verdict', 10);
            $table->char('content_hash', 64);
            $table->json('unsupported_statements');
            $table->text('neutrality_notes')->nullable();
            $table->boolean('passed');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        // Older code cannot read a users row with the role "ai_desk": give a converted account its former role back
        // and switch a created one off as a reader (the same as `php artisan newsroom:before-rollback --confirm`).
        \App\Services\Newsroom\NewsroomAccount::releaseForRollback();
        Schema::dropIfExists('newsroom_verifications');
        Schema::dropIfExists('newsroom_packages');
        Schema::dropIfExists('newsroom_idempotency_keys');
        Schema::dropIfExists('newsroom_tokens');
        Schema::table('articles', fn (Blueprint $table) => $table->dropColumn('ai_generated'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('is_system'));
    }
};
