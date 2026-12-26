<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Commerce section 30: "when this happens, do that", its history, and when the regular work of the shop last ran. Only adds new tables. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_tasks', function (Blueprint $table) {
            $table->id();
            $table->string('command', 60)->unique();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('finished_at')->nullable();
            // The last time it ended well.
            $table->dateTime('good_at')->nullable();
            $table->unsignedSmallInteger('code')->nullable();
        });
        Schema::create('shop_rules', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            $table->string('event', 30);
            $table->json('options');
            $table->json('steps');
            $table->boolean('is_on')->default(false);
            // Only what happens after this counts.
            $table->dateTime('on_since')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        // The books keep the order of a buyer who deleted their account. This says that nothing more may be written about them because of it.
        Schema::table('shop_orders', function (Blueprint $table) {
            $table->dateTime('buyer_forgotten_at')->nullable();
        });
        // Last: the code uses all of it once this one is there (App\Services\Shop\Rules\Rules::ready).
        Schema::create('shop_rule_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rule_id')->constrained('shop_rules')->cascadeOnDelete();
            // What the rule waited for when this was written: who may be told depends on it.
            $table->string('event', 30);
            // What it was about, once for each rule. Never holds a buyer's name or address.
            $table->string('subject', 120);
            $table->string('title', 250);
            $table->text('body')->nullable();
            $table->string('url', 300);
            // Whose tag it is, is read from the order at that moment and not kept here.
            $table->foreignId('order_id')->nullable()->constrained('shop_orders')->nullOnDelete();
            $table->string('state', 12);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->dateTime('next_at')->nullable();
            $table->json('steps_done');
            $table->string('problem', 200)->nullable();
            // Something that lasts, like a low stock: when it was over. It can be told again after that.
            $table->dateTime('ended_at')->nullable();
            $table->timestamps();
            $table->unique(['rule_id', 'subject']);
            $table->index(['state', 'next_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        foreach (['shop_rule_runs', 'shop_rules', 'shop_tasks'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('shop_orders', fn (Blueprint $table) => $table->dropColumn('buyer_forgotten_at'));
    }
};
