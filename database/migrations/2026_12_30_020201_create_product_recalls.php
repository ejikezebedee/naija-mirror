<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Commerce milestone 17: recalls and safety warnings, and which buyers were told. Only adds. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_recalls', function (Blueprint $table) {
            $table->id();
            // The recall outlives the product, so its name is kept here too.
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->string('product_name', 160);
            $table->string('kind', 10);
            $table->string('status', 10)->default('draft');
            $table->json('sizes')->nullable();
            $table->date('sold_from')->nullable();
            $table->date('sold_until')->nullable();
            $table->string('identifier', 200)->nullable();
            $table->text('hazard')->nullable();
            $table->text('hazard_de')->nullable();
            $table->text('todo')->nullable();
            $table->text('todo_de')->nullable();
            $table->json('remedies')->nullable();
            $table->boolean('only_one')->default(false);
            $table->string('phone', 60)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('published_at')->nullable();
            $table->dateTime('ended_at')->nullable();
            $table->timestamps();
        });
        Schema::create('product_recall_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recall_id')->constrained('product_recalls')->cascadeOnDelete();
            $table->foreignId('order_id')->constrained('shop_orders')->cascadeOnDelete();
            $table->string('status', 10)->default('waiting');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('sent_at')->nullable();
            $table->timestamps();
            // Nobody is told twice about the same recall.
            $table->unique(['recall_id', 'order_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_recall_notices');
        Schema::dropIfExists('product_recalls');
    }
};
