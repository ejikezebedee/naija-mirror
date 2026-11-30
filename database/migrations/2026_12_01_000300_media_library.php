<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('media', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            // staging -> approved | rejected. Only approved assets are copied to the public disk.
            $table->string('status', 20)->default('staging');
            $table->string('original_name', 255);
            $table->string('mime', 60);
            $table->unsignedBigInteger('size');
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            $table->char('sha256', 64)->index();
            $table->string('alt', 300)->nullable();
            $table->string('caption', 500)->nullable();
            $table->string('credit', 200)->nullable();
            $table->string('license', 200)->nullable();
            $table->string('source_url', 2048)->nullable();
            // pending | clean | infected | unavailable | error
            $table->string('scan_status', 20)->default('pending');
            $table->string('scan_detail', 255)->nullable();
            $table->json('variants')->nullable();
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media');
    }
};
