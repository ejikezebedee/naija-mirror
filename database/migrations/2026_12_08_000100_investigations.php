<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Investigation centre (Master plan module 06): restricted investigations seen only by their team (and the
 * platform owner), an evidence store whose files are encrypted at rest and whose confidential source references
 * are encrypted, and an append-only notes log. Every view, download and reveal is audited.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('investigations', function (Blueprint $table) {
            $table->id();
            $table->string('codename', 120);
            $table->text('summary')->nullable();
            $table->string('status', 20)->default('open');
            $table->foreignId('lead_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('article_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('investigation_user', function (Blueprint $table) {
            $table->foreignId('investigation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('added_at')->nullable();
            $table->primary(['investigation_id', 'user_id']);
        });

        Schema::create('investigation_evidence', function (Blueprint $table) {
            $table->id();
            $table->foreignId('investigation_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->string('title', 250);
            $table->text('description')->nullable();
            $table->text('source_ref')->nullable();
            $table->string('reference_url', 2048)->nullable();
            $table->string('file_path', 300)->nullable();
            $table->string('file_name', 200)->nullable();
            $table->string('mime', 100)->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->char('sha256', 64)->nullable();
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['investigation_id', 'created_at']);
        });

        Schema::create('investigation_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('investigation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['investigation_notes', 'investigation_evidence', 'investigation_user', 'investigations'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
