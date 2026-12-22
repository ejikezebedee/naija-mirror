<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Membership and gifts. People are known by the same one-way email hash as reader sign-in; the address itself is stored
 * encrypted, because receipts and gift links are sent to it. No card details: those stay with the payment company.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('memberships', function (Blueprint $table) {
            $table->id();
            $table->char('email_hash', 64)->unique();
            $table->text('email');
            $table->string('plan', 10);
            $table->string('source', 10);
            $table->boolean('renews')->default(false);
            $table->dateTime('started_at');
            $table->dateTime('ends_at')->index();
            $table->timestamps();
        });
        Schema::create('membership_orders', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->string('kind', 10);
            $table->string('plan', 10);
            $table->unsignedSmallInteger('quantity')->default(1);
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->char('email_hash', 64)->index();
            $table->text('email');
            $table->text('gift')->nullable();
            $table->string('status', 10)->default('pending')->index();
            $table->string('provider', 30);
            $table->string('provider_reference', 190)->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->timestamps();
            $table->unique(['provider', 'provider_reference']);
        });
        Schema::create('membership_gifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('membership_orders')->cascadeOnDelete();
            $table->text('recipient_email');
            $table->string('plan', 10);
            $table->char('token_hash', 64)->unique();
            $table->dateTime('sent_at')->nullable();
            $table->dateTime('redeemed_at')->nullable();
            $table->dateTime('expires_at');
            $table->timestamps();
        });
        Schema::table('articles', function (Blueprint $table) {
            $table->boolean('members_only')->default(false);
            $table->dateTime('members_until')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('articles', fn (Blueprint $table) => $table->dropColumn(['members_only', 'members_until']));
        Schema::dropIfExists('membership_gifts');
        Schema::dropIfExists('membership_orders');
        Schema::dropIfExists('memberships');
    }
};
