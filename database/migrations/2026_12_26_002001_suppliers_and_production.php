<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Commerce milestone 12. Only adds: the previous version of the site keeps working on this database. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->char('country', 2)->nullable();
            $table->json('ships_to')->nullable();
            $table->string('agreement', 10)->default('none');
            $table->date('agreement_on')->nullable();
            $table->date('agreement_until')->nullable();
            $table->unsignedSmallInteger('make_days')->nullable();
            $table->unsignedInteger('week_pieces')->nullable();
            $table->string('quality_note', 1000)->nullable();
            // How an order reaches them (App\Services\Shop\Suppliers\Channels).
            $table->string('channel', 20)->default('hand');
            $table->dateTime('paused_at')->nullable();
            $table->string('pause_note', 300)->nullable();
            $table->dateTime('checked_at')->nullable();
            $table->unsignedBigInteger('checked_by')->nullable();
            $table->string('check_note', 300)->nullable();
            $table->text('bank')->nullable();
        });
        Schema::table('supplier_products', function (Blueprint $table) {
            $table->unsignedBigInteger('cost_minor')->nullable();
            $table->char('currency', 3)->nullable();
            $table->unsignedInteger('min_quantity')->nullable();
            // 1 = asked first.
            $table->unsignedTinyInteger('turn')->nullable();
        });
        // Whose orders somebody with the role "supplier" sees. One person belongs to one supplier.
        Schema::create('supplier_users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained('suppliers')->cascadeOnDelete();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->timestamp('created_at')->nullable();
        });
        // How a product is made, so that nobody types it for every order.
        Schema::create('product_makings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->unique()->constrained('products')->cascadeOnDelete();
            $table->string('method', 20)->nullable();
            $table->string('blank', 160)->nullable();
            $table->string('colour', 60)->nullable();
            $table->string('neck_label', 160)->nullable();
            $table->string('packaging', 160)->nullable();
            $table->string('note', 1000)->nullable();
            $table->timestamps();
        });
        Schema::create('supplier_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->foreignId('order_id')->constrained('shop_orders')->restrictOnDelete();
            $table->string('status', 12)->default('draft')->index();
            $table->char('currency', 3);
            $table->unsignedBigInteger('delivery_minor')->nullable();
            // "shop": to the owner. "buyer": straight to the customer.
            $table->string('ship_to', 6)->default('shop');
            $table->string('note', 1000)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->dateTime('approved_at')->nullable();
            $table->dateTime('sent_at')->nullable();
            $table->dateTime('confirmed_at')->nullable();
            $table->dateTime('dispatched_at')->nullable();
            $table->dateTime('arrived_at')->nullable();
            $table->dateTime('ended_at')->nullable();
            $table->date('expected_on')->nullable();
            $table->string('their_number', 80)->nullable();
            $table->string('tracking', 200)->nullable();
            $table->string('ended_note', 300)->nullable();
            $table->string('invoice_number', 80)->nullable();
            $table->unsignedBigInteger('invoice_minor')->nullable();
            $table->date('invoice_on')->nullable();
            $table->date('paid_on')->nullable();
            $table->string('problem', 500)->nullable();
            $table->dateTime('problem_at')->nullable();
            $table->dateTime('problem_solved_at')->nullable();
            $table->dateTime('late_told_at')->nullable();
            $table->timestamps();
        });
        Schema::create('supplier_order_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_order_id')->constrained('supplier_orders')->cascadeOnDelete();
            $table->foreignId('item_id')->constrained('shop_order_items')->restrictOnDelete();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $this->option($table);
            $table->string('name', 160);
            $table->string('sku', 90)->nullable();
            $table->string('their_code', 80)->nullable();
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('unit_minor')->nullable();
            // The job whose bad pieces these replace: they are not new pieces of the customer's order.
            $table->unsignedBigInteger('again_of')->nullable();
            // The form it came from, so pressing twice counts once.
            $table->uuid('form')->nullable()->index();
        });
        Schema::create('production_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 10)->default('order');
            $table->string('status', 12)->default('waiting')->index();
            $table->foreignId('order_id')->nullable()->constrained('shop_orders')->restrictOnDelete();
            $table->foreignId('item_id')->nullable()->constrained('shop_order_items')->restrictOnDelete();
            // Null when it is made in the owner's own workshop.
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->restrictOnDelete();
            $table->foreignId('supplier_order_id')->nullable()->constrained('supplier_orders')->nullOnDelete();
            $table->foreignId('again_of')->nullable()->constrained('production_jobs')->restrictOnDelete();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->foreignId('artwork_id')->nullable()->constrained('order_artworks')->restrictOnDelete();
            $this->option($table);
            $table->string('name', 160);
            $table->string('sku', 90)->nullable();
            $table->unsignedInteger('quantity');
            $table->string('colour', 60)->nullable();
            $table->string('method', 20)->nullable();
            $table->string('blank', 160)->nullable();
            $table->string('neck_label', 160)->nullable();
            $table->string('packaging', 160)->nullable();
            $table->string('positions', 300)->nullable();
            $table->string('note', 1000)->nullable();
            $table->string('reason', 300)->nullable();
            $table->date('due_on')->nullable();
            $table->unsignedBigInteger('cost_minor')->nullable();
            $table->char('currency', 3)->nullable();
            $table->unsignedInteger('good')->nullable();
            $table->unsignedInteger('bad')->nullable();
            $table->dateTime('made_at')->nullable();
            $table->dateTime('checked_at')->nullable();
            $table->dateTime('late_told_at')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            // One form makes one sample, also when it arrives twice at the same moment.
            $table->uuid('form')->nullable()->unique();
            $table->timestamps();
        });
        Schema::create('quality_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_id')->constrained('production_jobs')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('good');
            $table->unsignedInteger('bad');
            $table->string('note', 500)->nullable();
            $table->timestamp('created_at')->nullable();
        });
        // Papers of a supplier, and photos of a check. On the private disk only.
        Schema::create('supplier_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->restrictOnDelete();
            $table->foreignId('check_id')->nullable()->constrained('quality_checks')->restrictOnDelete();
            $table->string('kind', 12);
            $table->string('name', 160);
            $table->string('path', 120);
            $table->string('type', 60);
            $table->unsignedInteger('size');
            $table->char('sha256', 64);
            $table->date('valid_until')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
        });
        // Last: the code uses everything above once this one is there (App\Services\Shop\Suppliers\Supply::ready).
        Schema::create('supply_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_order_id')->nullable()->constrained('supplier_orders')->cascadeOnDelete();
            $table->foreignId('job_id')->nullable()->constrained('production_jobs')->cascadeOnDelete();
            $table->string('event', 30);
            $table->string('note', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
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
        foreach (['supply_events', 'supplier_files', 'quality_checks', 'production_jobs', 'supplier_order_lines', 'supplier_orders', 'product_makings', 'supplier_users'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('supplier_products', fn (Blueprint $table) => $table->dropColumn(['cost_minor', 'currency', 'min_quantity', 'turn']));
        Schema::table('suppliers', fn (Blueprint $table) => $table->dropColumn(['country', 'ships_to', 'agreement', 'agreement_on', 'agreement_until', 'make_days', 'week_pieces', 'quality_note', 'channel',
            'paused_at', 'pause_note', 'checked_at', 'checked_by', 'check_note', 'bank']));
    }
};
