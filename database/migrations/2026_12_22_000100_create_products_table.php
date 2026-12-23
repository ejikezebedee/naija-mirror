<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The shop (/shop): digital products, clothing and music. Additive: no existing table changes. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('name', 160);
            $table->string('slug', 180)->unique();
            $table->string('type', 20)->index();
            $table->text('description')->nullable();
            $table->unsignedBigInteger('price_minor')->nullable();
            $table->char('currency', 3)->default('NGN');
            $table->foreignId('media_id')->nullable()->constrained('media')->nullOnDelete();
            $table->string('buy_url', 2048)->nullable();
            $table->boolean('published')->default(false)->index();
            $table->integer('position')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
