<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Commerce section 32: versions, limits and history of the files buyers download. Only adds new tables. */
return new class extends Migration
{
    public function up(): void
    {
        // Every file a product ever had. The one on the product itself (products.file_path) is the one that is sold now.
        Schema::create('product_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->string('label', 40)->nullable();
            $table->string('note', 1000)->nullable();
            $table->string('file_path');
            $table->string('file_name');
            $table->unsignedBigInteger('file_size')->default(0);
            // Buyers who asked for it get an email; told_at is when the last one left.
            $table->boolean('tell')->default(false);
            $table->dateTime('told_at')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['product_id', 'number']);
        });
        // The owner's rules for new buyers. An empty number is no limit.
        Schema::create('product_file_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->unique()->constrained('products')->cascadeOnDelete();
            $table->unsignedSmallInteger('most')->nullable();
            $table->unsignedSmallInteger('days')->nullable();
            $table->text('licence')->nullable();
            $table->boolean('updates')->default(true);
            $table->string('preview_path')->nullable();
            $table->string('preview_name')->nullable();
            $table->timestamps();
        });
        // What one buyer was promised, copied when they ordered, so a later change of the rules takes nothing away.
        Schema::create('shop_file_rights', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('order_item_id')->unique()->constrained('shop_order_items')->cascadeOnDelete();
            $table->foreignId('version_id')->nullable()->constrained('product_versions')->nullOnDelete();
            $table->unsignedSmallInteger('most')->nullable();
            $table->unsignedSmallInteger('days')->nullable();
            $table->text('licence')->nullable();
            $table->boolean('updates')->default(true);
            // What the office gave on top.
            $table->unsignedSmallInteger('extra')->default(0);
            $table->dateTime('longer_until')->nullable();
            $table->dateTime('stopped_at')->nullable();
            // They asked to hear of new versions, and the last one they heard of.
            $table->boolean('tell')->default(false);
            $table->unsignedInteger('told_number')->nullable();
            $table->timestamps();
        });
        // When which version was downloaded. No address and no device of the person.
        Schema::create('shop_file_downloads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_item_id')->constrained('shop_order_items')->cascadeOnDelete();
            $table->foreignId('version_id')->nullable()->constrained('product_versions')->nullOnDelete();
            $table->boolean('by_link')->default(false);
            // How often it started again or went on without counting as a new one.
            $table->unsignedSmallInteger('again')->default(0);
            $table->dateTime('created_at');
            $table->index(['order_item_id', 'created_at']);
        });
        foreach (DB::table('products')->whereNotNull('file_path')->orderBy('id')->get(['id', 'file_path', 'file_name', 'file_size', 'updated_at']) as $product) {
            DB::table('product_versions')->insert(['product_id' => $product->id, 'number' => 1, 'file_path' => $product->file_path, 'file_name' => $product->file_name ?? 'download', 'file_size' => (int) $product->file_size,
                'created_at' => $product->updated_at, 'updated_at' => $product->updated_at]);
        }
    }

    public function down(): void
    {
        foreach (['shop_file_downloads', 'shop_file_rights', 'product_file_rules', 'product_versions'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
