<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Data journalism (enterprise Stage 3B): datasets uploaded as CSV with source, licence and method notes,
 * and charts drawn from them that stories embed with a "[chart:N]" line.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('datasets', function (Blueprint $table) {
            $table->id();
            $table->string('title', 200);
            $table->string('slug', 120)->unique();
            $table->text('summary')->nullable();
            $table->string('source_name', 200);
            $table->string('source_url', 2048)->nullable();
            $table->string('licence', 200)->nullable();
            $table->text('methodology')->nullable();
            $table->json('columns');
            $table->longText('rows');
            $table->unsignedInteger('row_count')->default(0);
            $table->boolean('decimal_comma')->default(false);
            $table->string('status', 20)->default('draft')->index();
            $table->timestamp('published_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('last_edited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('data_charts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dataset_id')->constrained()->cascadeOnDelete();
            $table->string('title', 200);
            $table->string('type', 20);
            $table->unsignedSmallInteger('label_column')->default(0);
            $table->json('value_columns');
            $table->string('unit', 40)->nullable();
            $table->string('caption', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_charts');
        Schema::dropIfExists('datasets');
    }
};
