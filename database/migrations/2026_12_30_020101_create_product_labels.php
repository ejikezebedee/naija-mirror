<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Commerce milestone 17: what must stand beside a product. Only adds: the previous version of the site keeps working on this database. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('size_charts', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            // "garment": the T-shirt lying flat; "body": the person who wears it.
            $table->string('measured', 10);
            $table->json('columns');
            $table->json('sizes');
            $table->string('note', 300)->nullable();
            $table->timestamps();
        });
        Schema::create('shop_makers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 160);
            $table->string('address', 400);
            $table->string('country', 2);
            $table->string('contact', 200);
            $table->timestamps();
        });
        // Every price a product was on show for, and the times it was not on show (prices is null). Never rewritten.
        Schema::create('product_price_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->json('prices')->nullable();
            $table->dateTime('created_at');
            $table->index(['product_id', 'created_at']);
        });
        foreach (DB::table('products')->orderBy('id')->get() as $product) {
            $prices = array_filter(($product->price_minor === null ? [] : [$product->currency => (int) $product->price_minor]) + (json_decode((string) ($product->other_prices ?? ''), true) ?: []), fn ($minor) => $minor !== null);
            ksort($prices);
            DB::table('product_price_steps')->insert(['product_id' => $product->id, 'prices' => $product->published && $product->archived_at === null ? json_encode($prices, JSON_FORCE_OBJECT) : null, 'created_at' => now()]);
        }
        // Last: the code uses the tables above once this one is there (App\Models\ProductLabel::ready).
        Schema::create('product_labels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->unique()->constrained('products')->cascadeOnDelete();
            $table->foreignId('size_chart_id')->nullable()->constrained('size_charts')->nullOnDelete();
            $table->foreignId('maker_id')->nullable()->constrained('shop_makers')->nullOnDelete();
            $table->foreignId('responsible_id')->nullable()->constrained('shop_makers')->nullOnDelete();
            $table->json('fibres')->nullable();
            $table->boolean('animal_parts')->default(false);
            $table->json('care')->nullable();
            $table->string('identifier', 120)->nullable();
            $table->text('warnings')->nullable();
            $table->text('warnings_de')->nullable();
            $table->boolean('no_warnings')->default(false);
            $table->boolean('show_reduced')->default(false);
            // Where it may be sent: {"only": true|false, "countries": ["DE", ...]}; null for everywhere the shop delivers.
            $table->json('countries')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_labels');
        Schema::dropIfExists('product_price_steps');
        Schema::dropIfExists('shop_makers');
        Schema::dropIfExists('size_charts');
    }
};
