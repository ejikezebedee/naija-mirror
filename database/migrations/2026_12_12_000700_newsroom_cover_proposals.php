<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Covers for live AI stories that went out without a photo (owner, 2026-12-12), with the same separation of duties as
 * packages (docs/newsroom/ARCHITECTURE.md §5): the research token proposes a Commons photo for a story, a different
 * (verify) token records the independent check bound to the proposal's content hash, and only then may a third
 * (publish) token put it on the story. Rows are kept as the record of who did what.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('newsroom_cover_proposals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('article_id')->constrained()->cascadeOnDelete();
            $table->foreignId('media_id')->constrained('media')->restrictOnDelete();
            $table->foreignId('newsroom_token_id')->constrained('newsroom_tokens')->restrictOnDelete();
            $table->foreignId('verified_by_token_id')->nullable()->constrained('newsroom_tokens')->restrictOnDelete();
            $table->foreignId('attached_by_token_id')->nullable()->constrained('newsroom_tokens')->restrictOnDelete();
            $table->string('status', 20)->index();
            $table->char('content_hash', 64);
            $table->unsignedInteger('story_revision');
            $table->json('gate_report')->nullable();
            $table->string('reason', 500)->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('attached_at')->nullable()->index();
            $table->timestamps();
            $table->index(['article_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('newsroom_cover_proposals');
    }
};
