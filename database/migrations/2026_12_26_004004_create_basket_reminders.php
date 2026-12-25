<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Customers who asked for an email when they leave something in the cart. Only adds: the previous version of the site keeps working. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('basket_reminders', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('email_hash', 64)->unique();
            // Encrypted: accounts keep no readable address, and this email needs one.
            $table->text('email');
            // The exact words the customer said yes to.
            $table->string('consent', 300);
            $table->timestamp('consented_at')->nullable();
            $table->timestamp('reminded_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('basket_reminders');
    }
};
