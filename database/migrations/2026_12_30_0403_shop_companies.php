<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Commerce section 33: companies that buy many pieces, the owner's price lists for them, and offers. Only adds new tables. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_price_lists', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            // The smallest order in each currency, in minor units, when the owner typed one.
            $table->json('least')->nullable();
            $table->timestamps();
        });
        Schema::create('shop_price_list_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('price_list_id')->constrained('shop_price_lists')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->char('currency', 3);
            // From this many pieces of the product, all sizes together. The lowest is the fewest a company can order.
            $table->unsignedInteger('from_quantity');
            $table->unsignedBigInteger('unit_minor');
            $table->timestamps();
            $table->unique(['price_list_id', 'product_id', 'currency', 'from_quantity'], 'shop_price_list_lines_step');
        });
        Schema::create('shop_companies', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('status', 12)->index();
            // Numbers, address, phone and what they wrote. Encrypted.
            $table->text('details')->nullable();
            $table->foreignId('price_list_id')->nullable()->constrained('shop_price_lists')->nullOnDelete();
            // The colleague who looks after them. The company sees the name.
            $table->foreignId('manager_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('answer')->nullable();
            $table->text('note')->nullable();
            $table->dateTime('answered_at')->nullable();
            $table->timestamps();
        });
        Schema::create('shop_company_people', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('shop_companies')->cascadeOnDelete();
            // One account belongs to one company.
            $table->char('email_hash', 64)->unique();
            $table->text('email');
            $table->text('name');
            $table->boolean('is_main')->default(false);
            $table->boolean('may_order')->default(false);
            $table->timestamps();
        });
        Schema::create('shop_quotes', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('shop_companies')->cascadeOnDelete();
            $table->foreignId('person_id')->nullable()->constrained('shop_company_people')->nullOnDelete();
            $table->string('status', 12)->index();
            $table->char('currency', 3);
            $table->text('words')->nullable();
            $table->text('answer')->nullable();
            $table->date('valid_until')->nullable();
            $table->foreignId('order_id')->nullable()->constrained('shop_orders')->nullOnDelete();
            $table->timestamps();
        });
        Schema::create('shop_quote_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('quote_id')->constrained('shop_quotes')->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->string('name', 200);
            $table->string('option', 40)->nullable();
            $table->unsignedInteger('quantity');
            // Only the owner types it.
            $table->unsignedBigInteger('unit_minor')->nullable();
        });
        // Last: the code uses all of it once this one is there (App\Services\Shop\Wholesale\Companies::ready).
        Schema::create('shop_company_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->unique()->constrained('shop_orders')->cascadeOnDelete();
            $table->foreignId('company_id')->constrained('shop_companies')->cascadeOnDelete();
            $table->foreignId('person_id')->nullable()->constrained('shop_company_people')->nullOnDelete();
            // Their own number for this order.
            $table->string('po_number', 60)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['shop_company_orders', 'shop_quote_lines', 'shop_quotes', 'shop_company_people', 'shop_companies', 'shop_price_list_lines', 'shop_price_lists'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
