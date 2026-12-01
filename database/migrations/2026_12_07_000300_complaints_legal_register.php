<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Moderation centre and legal compliance (Master plan modules 20 and 27): formal reader complaints about
 * published content with a decision and one independent appeal, and a restricted register of legal matters.
 * Complainants' name and email are encrypted and removed two years after the complaint is closed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('complaints', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 16)->unique();
            $table->string('type', 20);
            $table->foreignId('article_id')->nullable()->constrained()->nullOnDelete();
            $table->string('article_url', 500)->nullable();
            $table->text('description');
            $table->text('outcome_sought')->nullable();
            $table->text('name')->nullable();
            $table->text('email')->nullable();
            $table->string('status', 20)->default('received');
            $table->text('decision')->nullable();
            $table->foreignId('correction_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('appeal_text')->nullable();
            $table->timestamp('appealed_at')->nullable();
            $table->string('appeal_status', 20)->nullable();
            $table->text('appeal_decision')->nullable();
            $table->foreignId('appeal_decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('appeal_decided_at')->nullable();
            $table->text('internal_note')->nullable();
            $table->char('fingerprint', 64)->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });

        Schema::create('legal_matters', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20);
            $table->string('title', 250);
            $table->string('counterparty', 200)->nullable();
            $table->foreignId('article_id')->nullable()->constrained()->nullOnDelete();
            $table->date('received_on');
            $table->date('deadline_on')->nullable();
            $table->string('status', 12)->default('open');
            $table->text('summary')->nullable();
            $table->text('outcome')->nullable();
            $table->string('document_url', 2048)->nullable();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'deadline_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legal_matters');
        Schema::dropIfExists('complaints');
    }
};
