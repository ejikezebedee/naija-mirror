<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Commerce milestone 02. Only adds: the previous version of the site keeps working on this database. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->string('sku', 40)->nullable()->unique()->after('slug'));
        Schema::table('shop_order_items', fn (Blueprint $table) => $table->string('sku', 90)->nullable()->after('option'));
        Schema::table('shop_orders', fn (Blueprint $table) => $table->char('fingerprint', 64)->nullable()->index()->after('uuid'));

        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            // The size; empty for a product without sizes. "m" and "M" are two sizes, as in products.options.
            $option = $table->string('option', 40)->default('');
            if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
                $option->collation('utf8mb4_bin');
            }
            $table->string('sku', 90)->nullable()->unique();
            $table->string('sku_base', 90)->nullable();
            $table->unsignedInteger('stock')->nullable();
            $table->boolean('active')->default(true);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
            $table->unique(['product_id', 'option']);
        });
        Schema::create('shop_order_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('shop_orders')->cascadeOnDelete();
            $table->string('event', 30);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('created_at');
        });
        // Last: the code uses the new tables once this one is there (App\Services\Shop\Stock::ready).
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('option', 40)->nullable();
            $table->string('reason', 20);
            $table->unsignedInteger('before')->nullable();
            $table->unsignedInteger('after')->nullable();
            $table->foreignId('order_id')->nullable()->constrained('shop_orders')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('shop_order_events');
        Schema::dropIfExists('product_variants');
        Schema::table('shop_orders', function (Blueprint $table) {
            $table->dropIndex(['fingerprint']);
            $table->dropColumn('fingerprint');
        });
        Schema::table('shop_order_items', fn (Blueprint $table) => $table->dropColumn('sku'));
        Schema::table('products', function (Blueprint $table) {
            $table->dropUnique(['sku']);
            $table->dropColumn('sku');
        });
    }
};
