<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Government institutions and officeholder terms. A term with an end date is a historical record;
 * a term without one is current. Same provenance and verification rules as the other records.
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
        $table->foreignId('last_edited_by')->nullable()->constrained('users')->nullOnDelete();
        $table->timestamps();
        $table->index(['status', 'published_at']);
    }

    public function up(): void
    {
        Schema::create('political_institutions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('country_id')->constrained()->restrictOnDelete();
            $table->string('name', 200);
            $table->string('slug', 220)->unique();
            $table->string('branch', 30);
            $table->text('summary')->nullable();
            $table->string('official_url', 2048)->nullable();
            $this->editorialState($table);
            $table->index(['country_id', 'branch']);
        });

        Schema::create('political_offices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('figure_id')->constrained('political_figures')->restrictOnDelete();
            $table->foreignId('institution_id')->nullable()->constrained('political_institutions')->nullOnDelete();
            $table->string('title', 200);
            $table->string('slug', 220)->unique();
            $table->string('jurisdiction', 160)->nullable();
            $table->date('started_on')->nullable();
            $table->date('ended_on')->nullable();
            $table->text('summary')->nullable();
            $table->string('official_url', 2048)->nullable();
            $this->editorialState($table);
            $table->index(['figure_id', 'started_on']);
            $table->index(['institution_id', 'ended_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('political_offices');
        Schema::dropIfExists('political_institutions');
    }
};
