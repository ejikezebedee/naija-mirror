<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Commerce milestone 07. Only adds. designs comes last: when it is there, everything else is (Product::hasStudio). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->json('studio')->nullable());
        Schema::create('design_files', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->string('owner', 65)->index();
            $table->string('name', 160);
            $table->string('path', 120);
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            $table->char('sha256', 64);
            $table->dateTime('rights_at');
            $table->timestamps();
        });
        Schema::create('order_artworks', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->string('owner', 65)->index();
            $table->unsignedBigInteger('design_id')->nullable()->index();
            $table->unsignedBigInteger('product_id')->index();
            $table->string('name', 80);
            $table->json('content');
            $table->json('areas');
            $table->json('files');
            $table->char('sha256', 64);
            $table->dateTime('approved_at');
            $table->timestamp('created_at')->nullable();
        });
        // The database itself refuses to delete a design somebody ordered.
        Schema::table('shop_order_items', fn (Blueprint $table) => $table->foreignId('artwork_id')->nullable()->constrained('order_artworks')->restrictOnDelete());
        Schema::create('design_versions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('design_id')->index();
            $table->unsignedInteger('revision');
            $table->json('content');
            $table->timestamp('created_at')->nullable();
        });
        Schema::create('designs', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->string('owner', 65)->index();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->string('name', 80);
            $table->json('content');
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::table('shop_order_items', fn (Blueprint $table) => $table->dropConstrainedForeignId('artwork_id'));
        foreach (['designs', 'design_versions', 'order_artworks', 'design_files'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('studio'));
    }
};
