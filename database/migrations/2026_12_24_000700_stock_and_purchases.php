<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Commerce milestone 08. Only adds: the previous version of the site keeps working on this database. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->unsignedSmallInteger('low_at')->nullable();
            $table->json('later')->nullable();
        });
        Schema::table('shop_order_items', function (Blueprint $table) {
            // Pieces paid for that were not there, and what the buyer read about them.
            $table->unsignedSmallInteger('owed')->default(0);
            $table->string('later_note', 300)->nullable();
        });
        Schema::table('product_variants', function (Blueprint $table) {
            $table->string('barcode', 14)->nullable()->unique();
            $table->string('shelf', 60)->nullable();
            $table->unsignedInteger('damaged')->default(0);
            $table->dateTime('low_told_at')->nullable();
        });
        // Places besides the main one. What is at the main place is the product's number without these.
        Schema::create('stock_places', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80)->unique();
            $table->string('note', 300)->nullable();
            // A place that is no longer used stays, for the history.
            $table->dateTime('closed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('stock_levels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('place_id')->constrained('stock_places')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $this->option($table);
            $table->unsignedInteger('quantity')->default(0);
            $table->string('shelf', 60)->nullable();
            $table->unique(['place_id', 'product_id', 'option']);
        });
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120)->unique();
            $table->text('contact')->nullable();
            $table->text('email')->nullable();
            $table->text('phone')->nullable();
            $table->string('website', 300)->nullable();
            $table->unsignedSmallInteger('lead_days')->nullable();
            $table->string('note', 1000)->nullable();
            $table->dateTime('archived_at')->nullable();
            $table->timestamps();
        });
        Schema::create('supplier_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained('suppliers')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $this->option($table);
            $table->string('code', 80)->nullable();
            $table->unsignedInteger('available')->nullable();
            $table->dateTime('checked_at')->nullable();
            $table->unique(['supplier_id', 'product_id', 'option']);
        });
        Schema::create('purchases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->string('status', 10)->default('draft')->index();
            $table->char('currency', 3);
            $table->unsignedBigInteger('delivery_minor')->nullable();
            $table->date('expected_on')->nullable();
            $table->string('note', 1000)->nullable();
            $table->dateTime('ordered_at')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        Schema::create('purchase_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_id')->constrained('purchases')->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $this->option($table);
            $table->string('name', 160);
            $table->string('sku', 90)->nullable();
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('unit_minor')->nullable();
            $table->unsignedInteger('received')->default(0);
            $table->unsignedInteger('damaged')->default(0);
        });
        Schema::table('stock_movements', function (Blueprint $table) {
            // Pieces that moved without changing the number: from place to place, or damaged ones.
            $table->unsignedInteger('quantity')->nullable();
            $table->foreignId('place_id')->nullable()->constrained('stock_places')->restrictOnDelete();
            $table->foreignId('to_place_id')->nullable()->constrained('stock_places')->restrictOnDelete();
            $table->foreignId('purchase_line_id')->nullable()->constrained('purchase_lines')->nullOnDelete();
            $table->string('lot', 60)->nullable();
            $table->string('note', 300)->nullable();
            // The form it came from, so pressing twice counts once.
            $table->uuid('form')->nullable()->index();
        });
        Schema::create('stocktakes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('place_id')->nullable()->constrained('stock_places')->nullOnDelete();
            $table->string('place_name', 80);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('closed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('stocktake_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stocktake_id')->constrained('stocktakes')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $this->option($table);
            // What the site said at the moment this number was written down.
            $table->unsignedInteger('expected');
            $table->unsignedInteger('counted');
            $table->unique(['stocktake_id', 'product_id', 'option']);
        });
        // Last: the code uses everything above once this one is there (App\Services\Shop\Stock::hasBook).
        Schema::create('stock_holds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('shop_orders')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $this->option($table);
            $table->unsignedSmallInteger('quantity');
            // Promised for later, because fewer were there.
            $table->unsignedSmallInteger('later')->default(0);
            $table->dateTime('until')->index();
        });
    }

    /** The size, empty for a product without sizes. "m" and "M" are two sizes, as in products.options. */
    private function option(Blueprint $table): void
    {
        $option = $table->string('option', 40)->default('');
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $option->collation('utf8mb4_bin');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_holds');
        Schema::dropIfExists('stocktake_lines');
        Schema::dropIfExists('stocktakes');
        Schema::table('stock_movements', function (Blueprint $table) {
            foreach (['place_id', 'to_place_id', 'purchase_line_id'] as $column) {
                $table->dropForeign([$column]);
            }
            $table->dropIndex(['form']);
        });
        Schema::table('stock_movements', fn (Blueprint $table) => $table->dropColumn(['quantity', 'place_id', 'to_place_id', 'purchase_line_id', 'lot', 'note', 'form']));
        foreach (['purchase_lines', 'purchases', 'supplier_products', 'suppliers', 'stock_levels', 'stock_places'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('product_variants', fn (Blueprint $table) => $table->dropUnique(['barcode']));
        Schema::table('product_variants', fn (Blueprint $table) => $table->dropColumn(['barcode', 'shelf', 'damaged', 'low_told_at']));
        Schema::table('shop_order_items', fn (Blueprint $table) => $table->dropColumn(['owed', 'later_note']));
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn(['low_at', 'later']));
    }
};
