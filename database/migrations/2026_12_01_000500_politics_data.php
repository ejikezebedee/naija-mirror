<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Political reference data. Every public record must carry provenance (official source)
 * and an explicit verification by a named staff member. Nothing is pre-filled except
 * country identity rows created by editors.
 */
return new class extends Migration
{
    private function editorialState(Blueprint $table): void
    {
        $table->string('status', 20)->default('draft');
        $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
        $table->timestamp('verified_at')->nullable();
        $table->timestamp('published_at')->nullable();
        $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
        $table->timestamps();
        $table->index(['status', 'published_at']);
    }

    public function up(): void
    {
        Schema::create('countries', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('slug', 140)->unique();
            $table->char('iso_code', 2)->unique();
            $table->text('summary')->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('political_parties', function (Blueprint $table) {
            $table->id();
            $table->foreignId('country_id')->constrained()->restrictOnDelete();
            $table->string('name', 200);
            $table->string('slug', 220)->unique();
            $table->string('abbreviation', 30)->nullable();
            $table->text('summary')->nullable();
            $table->string('official_url', 2048)->nullable();
            $this->editorialState($table);
        });

        Schema::create('political_figures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('country_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('party_id')->nullable()->constrained('political_parties')->nullOnDelete();
            $table->string('name', 200);
            $table->string('slug', 220)->unique();
            $table->string('current_role', 200)->nullable();
            $table->text('biography')->nullable();
            $table->string('official_url', 2048)->nullable();
            $this->editorialState($table);
        });

        Schema::create('legislation', function (Blueprint $table) {
            $table->id();
            $table->foreignId('country_id')->constrained()->restrictOnDelete();
            $table->foreignId('sponsor_id')->nullable()->constrained('political_figures')->nullOnDelete();
            $table->string('title', 300);
            $table->string('slug', 320)->unique();
            $table->string('bill_number', 80)->nullable();
            $table->string('chamber', 120)->nullable();
            $table->text('summary')->nullable();
            $table->string('current_stage', 40)->default('introduced');
            $table->date('introduced_on')->nullable();
            $table->string('official_url', 2048)->nullable();
            $this->editorialState($table);
        });

        Schema::create('legislation_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('legislation_id')->constrained('legislation')->cascadeOnDelete();
            $table->string('stage', 40);
            $table->date('occurred_on');
            $table->text('description')->nullable();
            $table->string('source_name', 200);
            $table->string('source_url', 2048)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['legislation_id', 'occurred_on']);
        });

        Schema::create('elections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('country_id')->constrained()->restrictOnDelete();
            $table->string('name', 250);
            $table->string('slug', 270)->unique();
            $table->string('election_type', 30);
            $table->string('scope', 160)->nullable();
            $table->date('election_date')->nullable();
            $table->text('summary')->nullable();
            $table->string('official_url', 2048)->nullable();
            $this->editorialState($table);
        });

        Schema::create('election_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('election_id')->constrained()->cascadeOnDelete();
            $table->foreignId('figure_id')->nullable()->constrained('political_figures')->nullOnDelete();
            $table->foreignId('party_id')->nullable()->constrained('political_parties')->nullOnDelete();
            $table->string('candidate_name', 200);
            $table->string('constituency', 160)->default('Overall');
            $table->unsignedBigInteger('votes')->nullable();
            $table->decimal('vote_share', 6, 3)->nullable();
            // provisional | certified | disputed | annulled
            $table->string('result_status', 20);
            $table->boolean('is_winner')->default(false);
            $table->timestamp('declared_at')->nullable();
            $table->string('source_name', 200);
            $table->string('source_url', 2048)->nullable();
            $table->timestamp('retrieved_at');
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['election_id', 'constituency']);
        });

        // Provenance records for any political entity.
        Schema::create('data_sources', function (Blueprint $table) {
            $table->id();
            $table->morphs('sourceable');
            $table->string('source_name', 200);
            $table->string('url', 2048)->nullable();
            $table->string('document_title', 300)->nullable();
            $table->date('retrieved_on');
            $table->text('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // Links reporting to political entities (profile pages list related coverage).
        Schema::create('article_politics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('article_id')->constrained()->cascadeOnDelete();
            $table->morphs('politicable');
            $table->unique(['article_id', 'politicable_type', 'politicable_id'], 'article_politics_unique');
        });
    }

    public function down(): void
    {
        foreach (['article_politics', 'data_sources', 'election_results', 'elections', 'legislation_events', 'legislation', 'political_figures', 'political_parties', 'countries'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
