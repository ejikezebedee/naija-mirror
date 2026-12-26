<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Papers for the buyer: payment confirmations, invoices, credit notes and cancellations (docs/SHOP.md). */
return new class extends Migration
{
    public function up(): void
    {
        // The last number given, for each kind and year. Its row is locked while a number is given, so there is no gap.
        Schema::create('shop_document_series', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 20);
            $table->unsignedSmallInteger('year');
            $table->unsignedInteger('last')->default(0);
            $table->timestamps();
            $table->unique(['kind', 'year']);
        });
        Schema::create('shop_documents', function (Blueprint $table): void {
            $table->id();
            $table->uuid()->unique();
            // What it is about, once: "invoice:12", "credit:34".
            $table->string('event', 60)->unique();
            $table->string('kind', 20);
            $table->string('number', 40)->nullable()->unique();
            $table->unsignedBigInteger('order_id')->index();
            $table->unsignedBigInteger('refund_id')->nullable()->index();
            $table->foreignId('corrects_id')->nullable()->constrained('shop_documents')->restrictOnDelete();
            $table->char('currency', 3);
            $table->unsignedBigInteger('amount_minor');
            $table->date('issued_on')->index();
            // Everything printed on it, encrypted; null once the time the owner set is over. The number stays.
            $table->longText('content')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->index(['kind', 'issued_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_documents');
        Schema::dropIfExists('shop_document_series');
    }
};
