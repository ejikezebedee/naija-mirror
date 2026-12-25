<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Commerce milestones 11 and 13. Only adds: the previous version of the site keeps working on this database. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_parcels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->unique()->constrained('products')->cascadeOnDelete();
            $table->unsignedInteger('weight_grams')->nullable();
            $table->unsignedInteger('length_mm')->nullable();
            $table->unsignedInteger('width_mm')->nullable();
            $table->unsignedInteger('height_mm')->nullable();
            $table->string('customs_name', 120)->nullable();
            $table->string('hs_code', 14)->nullable();
            $table->string('origin_country', 2)->nullable();
            // The owner's value for customs in each currency, in the smallest unit.
            $table->json('declared')->nullable();
            $table->timestamps();
        });
        Schema::table('shop_orders', function (Blueprint $table) {
            // How far the parcels are: part, sent, delivered or problem. Null while nothing was sent.
            $table->string('shipping_state', 12)->nullable();
            // Where the buyer collects the order, in the owner's words of that day.
            $table->json('pickup')->nullable();
        });
        Schema::table('shop_order_items', function (Blueprint $table) {
            // Pieces a refund put back into the stock, so a parcel that comes back later does not add them again.
            $table->unsignedInteger('put_back')->default(0);
        });
        Schema::create('shipments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('shop_orders')->cascadeOnDelete();
            $table->unsignedSmallInteger('number');
            $table->string('status', 16)->index();
            $table->string('carrier', 20);
            $table->string('carrier_name', 80)->nullable();
            $table->string('tracking', 200)->nullable();
            $table->string('tracking_url', 500)->nullable();
            $table->unsignedInteger('weight_grams')->nullable();
            // What the owner paid the carrier.
            $table->unsignedBigInteger('cost_minor')->nullable();
            $table->string('cost_currency', 3)->nullable();
            $table->dateTime('sent_at')->nullable();
            $table->dateTime('delivered_at')->nullable();
            // The form it came from, so pressing twice makes one parcel.
            $table->uuid('form_id')->nullable();
            $table->timestamps();
            $table->unique(['order_id', 'number']);
            $table->unique(['order_id', 'form_id']);
        });
        Schema::create('shipment_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shipment_id')->constrained('shipments')->cascadeOnDelete();
            $table->foreignId('order_item_id')->constrained('shop_order_items')->cascadeOnDelete();
            $table->unsignedInteger('quantity');
            // Pieces that left the stock again for this parcel, and pieces that came back into it.
            $table->unsignedInteger('taken')->default(0);
            $table->unsignedInteger('put_back')->default(0);
            $table->unique(['shipment_id', 'order_item_id']);
        });
        // Last: the code asks for this table before it uses anything above.
        Schema::create('shipment_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shipment_id')->constrained('shipments')->cascadeOnDelete();
            $table->string('status', 16);
            $table->string('reason', 16)->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shipment_events');
        Schema::dropIfExists('shipment_items');
        Schema::dropIfExists('shipments');
        Schema::table('shop_order_items', function (Blueprint $table) {
            $table->dropColumn('put_back');
        });
        Schema::table('shop_orders', function (Blueprint $table) {
            $table->dropColumn(['shipping_state', 'pickup']);
        });
        Schema::dropIfExists('product_parcels');
    }
};
