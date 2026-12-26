<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Commerce milestone 14: messages between buyers and the shop. Only adds. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_tickets', function (Blueprint $table) {
            $table->id();
            // The secret part of the buyer's link.
            $table->uuid()->unique();
            $table->string('number', 12)->unique();
            $table->char('email_hash', 64)->index();
            // Encrypted.
            $table->text('email');
            $table->text('name')->nullable();
            $table->text('subject');
            $table->foreignId('order_id')->nullable()->constrained('shop_orders')->nullOnDelete();
            $table->foreignId('return_id')->nullable()->constrained('shop_returns')->nullOnDelete();
            $table->string('source', 10);
            $table->string('status', 10)->index();
            $table->string('priority', 10)->default('normal');
            // The person in charge.
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('was_solved')->nullable();
            // Since when the buyer waits for us, counted from the first message or since it was opened again.
            $table->dateTime('opened_at');
            $table->dateTime('first_answer_at')->nullable();
            $table->dateTime('solved_at')->nullable();
            $table->dateTime('escalated_at')->nullable();
            $table->dateTime('last_message_at')->index();
            $table->timestamps();
        });
        Schema::create('shop_ticket_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained('shop_tickets')->cascadeOnDelete();
            // Made with the form, so pressing twice writes once.
            $table->uuid('form')->unique();
            // customer, staff, or note: a note is never shown to the buyer.
            $table->string('kind', 10);
            $table->text('body');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
        });
        // Last: the code uses all of them once this one is there (App\Services\Shop\Care\Tickets::ready).
        Schema::create('shop_ready_answers', function (Blueprint $table) {
            $table->id();
            $table->string('title', 100);
            $table->text('body');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['shop_ready_answers', 'shop_ticket_messages', 'shop_tickets'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
