<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Commerce milestone 09. Only adds: the previous version of the site keeps working on this database. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_baskets', function (Blueprint $table) {
            $table->id();
            $table->string('email_hash', 64)->unique();
            $table->json('lines');
            $table->json('saved');
            $table->timestamps();
            $table->index('updated_at');
        });
        Schema::table('shop_orders', function (Blueprint $table) {
            // The discount's own row may be changed later; the order keeps its name and what it took off.
            $table->unsignedBigInteger('discount_id')->nullable()->index();
            $table->string('discount_name', 80)->nullable();
            $table->unsignedBigInteger('discount_minor')->default(0);
            // While the buyer is on the payment page, the use counts already.
            $table->dateTime('discount_until')->nullable();
            $table->string('delivery_method', 80)->nullable();
            $table->string('delivery_days', 120)->nullable();
            // Null when it is not wrapped; 0 when the owner wraps for free.
            $table->unsignedBigInteger('wrap_minor')->nullable();
            $table->text('gift_message')->nullable();
            $table->text('billing')->nullable();
            // Tax is inside the amount, never on top. The rate is in hundredths of a percent.
            $table->unsignedBigInteger('tax_minor')->nullable();
            $table->unsignedSmallInteger('tax_rate')->nullable();
            $table->string('tax_country', 2)->nullable();
        });
        // Last: the code asks for this table before it uses anything above.
        Schema::create('shop_discounts', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            // Without a code it counts by itself.
            $table->string('code', 40)->nullable()->unique();
            $table->string('kind', 10);
            $table->unsignedSmallInteger('percent')->nullable();
            $table->json('amounts')->nullable();
            $table->json('minimum')->nullable();
            $table->json('products')->nullable();
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();
            $table->unsignedInteger('most')->nullable();
            $table->boolean('once')->default(false);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_discounts');
        Schema::table('shop_orders', function (Blueprint $table) {
            $table->dropIndex(['discount_id']);
            $table->dropColumn(['discount_id', 'discount_name', 'discount_minor', 'discount_until', 'delivery_method', 'delivery_days', 'wrap_minor', 'gift_message', 'billing', 'tax_minor', 'tax_rate', 'tax_country']);
        });
        Schema::dropIfExists('customer_baskets');
    }
};
