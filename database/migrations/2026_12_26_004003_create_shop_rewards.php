<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Loyalty points, invitations and partners. All of it stays closed until the owner enters his numbers. Only adds. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_orders', function (Blueprint $table) {
            $table->unsignedInteger('points_used')->default(0);
            $table->unsignedBigInteger('points_minor')->default(0);
            // Paid with points that had paid another order meanwhile.
            $table->boolean('points_short')->default(false);
            // When the payment company said that this payment cannot succeed: until then its page can still be paid.
            $table->dateTime('pay_closed_at')->nullable();
            // Whose link or code brought the buyer.
            $table->unsignedBigInteger('partner_id')->nullable()->index();
        });
        Schema::create('shop_partners', function (Blueprint $table) {
            $table->id();
            // friend = a customer who invites others for points; affiliate = a partner who gets a commission.
            $table->string('kind', 10);
            $table->string('email_hash', 64);
            $table->string('code', 20)->unique();
            $table->string('name', 80)->nullable();
            $table->text('email')->nullable();
            $table->text('about')->nullable();
            $table->string('status', 10);
            $table->unsignedInteger('visits')->default(0);
            $table->timestamps();
            $table->unique(['email_hash', 'kind']);
        });
        Schema::create('affiliate_payouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('partner_id')->constrained('shop_partners')->restrictOnDelete();
            $table->char('currency', 3);
            $table->unsignedBigInteger('amount_minor');
            $table->date('paid_on');
            $table->string('note', 200)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
        });
        Schema::create('affiliate_commissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('partner_id')->constrained('shop_partners')->restrictOnDelete();
            $table->foreignId('order_id')->unique()->constrained('shop_orders')->restrictOnDelete();
            $table->char('currency', 3);
            $table->unsignedBigInteger('base_minor');
            // In hundredths of a percent, as it was on that day.
            $table->unsignedSmallInteger('rate');
            $table->unsignedBigInteger('amount_minor');
            $table->string('status', 10);
            $table->dateTime('due_at');
            $table->foreignId('payout_id')->nullable()->constrained('affiliate_payouts')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['partner_id', 'status']);
        });
        // Points come and go only through this book. Last: the code asks for this table before it uses anything above.
        Schema::create('loyalty_entries', function (Blueprint $table) {
            $table->id();
            $table->string('email_hash', 64)->index();
            $table->foreignId('order_id')->nullable()->constrained('shop_orders')->nullOnDelete();
            $table->string('kind', 12);
            $table->integer('points');
            $table->string('note', 200)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            // However often an order is looked at, it counts once.
            $table->unique(['order_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loyalty_entries');
        Schema::dropIfExists('affiliate_commissions');
        Schema::dropIfExists('affiliate_payouts');
        Schema::dropIfExists('shop_partners');
        Schema::table('shop_orders', function (Blueprint $table) {
            $table->dropIndex(['partner_id']);
            $table->dropColumn(['points_used', 'points_minor', 'points_short', 'pay_closed_at', 'partner_id']);
        });
    }
};
