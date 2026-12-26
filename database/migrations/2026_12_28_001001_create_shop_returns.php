<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Commerce milestone 14: returns. Only adds: the previous version of the site keeps working on this database. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_order_items', function (Blueprint $table) {
            // Pieces the buyer sent back, wherever they are now; pieces that are not sent any more; and those of them nobody else can buy.
            $table->unsignedInteger('came_back')->default(0);
            $table->unsignedInteger('stopped')->default(0);
            $table->unsignedInteger('kept_out')->default(0);
        });
        Schema::create('shop_returns', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            // Made with the form, so pressing twice asks once.
            $table->uuid('form')->unique();
            $table->string('number', 12)->unique();
            $table->foreignId('order_id')->constrained('shop_orders')->restrictOnDelete();
            $table->string('kind', 12);
            $table->string('reason', 20);
            $table->string('wish', 10);
            $table->string('status', 12)->index();
            // Encrypted: what the buyer wrote, what we answered, and what they wrote after a no.
            $table->text('words')->nullable();
            $table->text('answer')->nullable();
            $table->text('objection')->nullable();
            $table->string('refusal', 20)->nullable();
            // The owner's number of days when they asked, and whether they were in time; empty when nobody can say.
            $table->unsignedSmallInteger('days')->nullable();
            $table->boolean('in_time')->nullable();
            $table->boolean('send_back')->nullable();
            $table->string('pays', 6)->nullable();
            $table->string('carrier_name', 80)->nullable();
            $table->string('tracking', 200)->nullable();
            // The refund: its number in shop_refunds, of which order, and what it is made of.
            $table->uuid('refund_key')->nullable()->unique();
            $table->foreignId('money_order_id')->nullable()->constrained('shop_orders')->restrictOnDelete();
            $table->unsignedBigInteger('refund_minor')->nullable();
            $table->unsignedBigInteger('value_minor')->nullable();
            $table->unsignedBigInteger('extras_minor')->nullable();
            // Refunds before this one: a part that went before they withdrew, or one that seemed to have failed and may still turn out
            // to have gone. Each with its number in shop_refunds, the amount, and how much of it was for delivery and wrapping.
            $table->json('earlier_refunds')->nullable();
            // What was taken off this refund because it went back for the same pieces in other requests, by their id.
            $table->json('earlier_from')->nullable();
            // The free order with the new pieces.
            $table->foreignId('new_order_id')->nullable()->unique()->constrained('shop_orders')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            // When they withdrew, and when our confirmation of that last left; empty when it did not.
            $table->dateTime('withdrew_at')->nullable();
            $table->dateTime('confirmed_at')->nullable();
            $table->unsignedSmallInteger('confirmations')->default(0);
            $table->dateTime('objected_at')->nullable();
            $table->dateTime('sent_at')->nullable();
            $table->dateTime('approved_at')->nullable();
            $table->dateTime('received_at')->nullable();
            $table->dateTime('inspected_at')->nullable();
            $table->dateTime('closed_at')->nullable()->index();
            $table->timestamps();
        });
        Schema::create('shop_return_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('return_id')->constrained('shop_returns')->cascadeOnDelete();
            $table->foreignId('order_item_id')->constrained('shop_order_items')->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->string('wish_option', 100)->nullable();
            // Of these, the ones that are not with the buyer and are not sent any more.
            $table->unsignedInteger('stopped')->default(0);
            // What somebody saw: good ones for others, damaged ones, and those that were not in the parcel.
            $table->unsignedInteger('back')->nullable();
            $table->unsignedInteger('bad')->nullable();
            $table->unsignedInteger('missing')->nullable();
            // Everything that was in the parcel, with those that are neither good nor damaged.
            $table->unsignedInteger('arrived')->nullable();
            // Pieces that turned up while the refund for them waited for its end.
            $table->unsignedInteger('found')->nullable();
            $table->string('condition', 20)->nullable();
            // The line of the free order that replaces it.
            $table->unsignedBigInteger('new_item_id')->nullable()->index();
            $table->unique(['return_id', 'order_item_id']);
        });
        // Photos of returns and of questions, on the private disk.
        Schema::create('shop_care_files', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('return_id')->nullable()->constrained('shop_returns')->cascadeOnDelete();
            $table->unsignedBigInteger('message_id')->nullable()->index();
            $table->string('path', 200);
            $table->unsignedInteger('size');
            $table->timestamp('created_at')->nullable();
        });
        // Last: the code uses all of them once this one is there (App\Services\Shop\Returns\Returns::ready).
        Schema::create('shop_return_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('return_id')->constrained('shop_returns')->cascadeOnDelete();
            $table->string('event', 20);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['shop_return_events', 'shop_care_files', 'shop_return_items', 'shop_returns'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('shop_order_items', fn (Blueprint $table) => $table->dropColumn(['came_back', 'stopped', 'kept_out']));
    }
};
