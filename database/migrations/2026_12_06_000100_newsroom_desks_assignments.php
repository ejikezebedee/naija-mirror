<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Newsroom management (Master plan module 03): desks own sections and have members; assignments give
 * work (a story, photos, a podcast, a fact check, a legal review ...) to a person with a deadline.
 * Section editors and multimedia producers review and publish only in their desks' sections.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('desks', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            $table->string('slug', 90)->unique();
            $table->string('description', 300)->nullable();
            $table->timestamps();
        });

        Schema::create('category_desk', function (Blueprint $table) {
            $table->foreignId('desk_id')->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->constrained()->cascadeOnDelete();
            $table->primary(['desk_id', 'category_id']);
        });

        Schema::create('desk_user', function (Blueprint $table) {
            $table->foreignId('desk_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->boolean('is_lead')->default(false);
            $table->primary(['desk_id', 'user_id']);
            $table->index('user_id');
        });

        Schema::create('assignments', function (Blueprint $table) {
            $table->id();
            $table->string('title', 200);
            $table->text('brief')->nullable();
            $table->string('type', 20)->default('story');
            $table->string('status', 20)->default('open');
            $table->string('priority', 10)->default('normal');
            $table->foreignId('desk_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('assignee_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('article_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('due_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->text('outcome')->nullable();
            $table->timestamps();
            $table->index(['status', 'due_at']);
            $table->index(['assignee_id', 'status']);
        });
    }

    public function down(): void
    {
        foreach (['assignments', 'desk_user', 'category_desk', 'desks'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
