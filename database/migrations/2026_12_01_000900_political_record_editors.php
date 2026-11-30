<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Everyone who changed a political record since it was last verified, one row per (record, user).
 * Insert-only (INSERT ... IGNORE on the unique key), so concurrent edits cannot lose an editor.
 * Rows for a record are deleted when it is verified. See App\Support\EditorTrail.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('political_record_editors', function (Blueprint $table) {
            $table->id();
            $table->string('editable_type', 60);
            $table->unsignedBigInteger('editable_id');
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->unique(['editable_type', 'editable_id', 'user_id'], 'political_record_editors_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('political_record_editors');
    }
};
