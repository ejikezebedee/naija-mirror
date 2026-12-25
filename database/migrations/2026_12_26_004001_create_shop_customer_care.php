<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Wish lists, reviews by buyers, and the owner's questions and answers. Only adds: the previous version of the site keeps working. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_wishes', function (Blueprint $table) {
            $table->id();
            $table->string('email_hash', 64);
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->unique(['email_hash', 'product_id']);
        });
        Schema::create('product_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            // The order that proves the writer bought it. Paid orders are never deleted.
            $table->unsignedBigInteger('order_id')->nullable()->index();
            $table->string('email_hash', 64)->index();
            $table->string('name', 60);
            $table->unsignedTinyInteger('stars');
            $table->text('text');
            $table->string('status', 10)->default('waiting');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->unique(['product_id', 'email_hash']);
            $table->index(['status', 'id']);
        });
        Schema::create('product_questions', function (Blueprint $table) {
            $table->id();
            // Without a product it is about the whole shop.
            $table->foreignId('product_id')->nullable()->constrained('products')->cascadeOnDelete();
            $table->string('question', 200);
            $table->text('answer');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_questions');
        Schema::dropIfExists('product_reviews');
        Schema::dropIfExists('shop_wishes');
    }
};
