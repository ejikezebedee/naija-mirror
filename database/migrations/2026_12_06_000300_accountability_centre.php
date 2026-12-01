<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Government Accountability Centre (Master plan module 22): public projects, promises and budget lines,
 * each with the political database's provenance and verification rules (nothing is public until a
 * colleague has verified it against an official source), dated updates, and moderated community reports.
 * Amounts are whole naira.
 */
return new class extends Migration
{
    private function editorialState(Blueprint $table): void
    {
        $table->text('summary')->nullable();
        $table->string('official_url', 2048)->nullable();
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
        Schema::create('public_projects', function (Blueprint $table) {
            $table->id();
            $table->string('title', 250);
            $table->string('slug', 220)->unique();
            $table->string('sector', 30);
            $table->string('state', 40);
            $table->string('lga', 120)->nullable();
            $table->string('agency', 200)->nullable();
            $table->string('contractor', 200)->nullable();
            $table->foreignId('figure_id')->nullable()->constrained('political_figures')->nullOnDelete();
            $table->unsignedBigInteger('budget_ngn')->nullable();
            $table->unsignedBigInteger('released_ngn')->nullable();
            $table->unsignedBigInteger('spent_ngn')->nullable();
            $table->string('project_status', 20)->default('announced');
            $table->date('announced_on')->nullable();
            $table->date('expected_completion_on')->nullable();
            $table->date('completed_on')->nullable();
            $this->editorialState($table);
            $table->index(['sector', 'state']);
        });

        Schema::create('public_commitments', function (Blueprint $table) {
            $table->id();
            $table->string('title', 250);
            $table->string('slug', 220)->unique();
            $table->foreignId('figure_id')->nullable()->constrained('political_figures')->nullOnDelete();
            $table->string('made_by', 200)->nullable();
            $table->date('made_on')->nullable();
            $table->date('deadline_on')->nullable();
            $table->string('sector', 30);
            $table->string('state', 40);
            $table->string('commitment_status', 20)->default('not_started');
            $table->text('quote')->nullable();
            $this->editorialState($table);
            $table->index(['commitment_status', 'sector']);
        });

        Schema::create('budget_lines', function (Blueprint $table) {
            $table->id();
            $table->string('title', 250);
            $table->string('slug', 220)->unique();
            $table->unsignedSmallInteger('fiscal_year');
            $table->string('state', 40);
            $table->string('sector', 30);
            $table->string('agency', 200)->nullable();
            $table->unsignedBigInteger('approved_ngn')->nullable();
            $table->unsignedBigInteger('released_ngn')->nullable();
            $table->unsignedBigInteger('spent_ngn')->nullable();
            $this->editorialState($table);
            $table->index(['fiscal_year', 'state']);
        });

        Schema::create('accountability_updates', function (Blueprint $table) {
            $table->id();
            $table->string('subject_type', 60);
            $table->unsignedBigInteger('subject_id');
            $table->date('happened_on');
            $table->string('title', 250);
            $table->text('note')->nullable();
            $table->string('source_url', 2048)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['subject_type', 'subject_id', 'happened_on']);
        });

        Schema::create('community_reports', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 16)->unique();
            $table->foreignId('project_id')->nullable()->constrained('public_projects')->nullOnDelete();
            $table->string('title', 200);
            $table->string('state', 40);
            $table->string('lga', 120)->nullable();
            $table->string('place', 200)->nullable();
            $table->text('description');
            $table->string('reporter_name', 120)->nullable();
            $table->text('contact')->nullable();
            $table->string('status', 20)->default('new');
            $table->text('staff_note')->nullable();
            $table->foreignId('handled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->char('fingerprint', 64)->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });

        // "Accountability reports": stories filed in this section appear on the Accountability hub.
        if (! DB::table('categories')->where('slug', 'accountability')->exists()) {
            DB::table('categories')->insert([
                'name' => 'Accountability', 'slug' => 'accountability', 'parent_id' => null,
                'description' => 'Evidence-led reporting on public projects, budgets and promises.',
                'position' => max(100, (int) DB::table('categories')->whereNull('parent_id')->max('position') + 1),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        $category = DB::table('categories')->where('slug', 'accountability')->value('id');
        if ($category && ! DB::table('articles')->where('category_id', $category)->exists()) {
            DB::table('categories')->where('id', $category)->delete();
        }
        foreach (['community_reports', 'accountability_updates', 'budget_lines', 'public_commitments', 'public_projects'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
