<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A graphic of the news engine knows the photo in it, so that what is learnt about the photo later holds for the graphic
 * too (App\Services\Media\NewsOnly). It only adds, may stay empty, and can run again. down() removes it only when unused.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('media', 'made_from_id')) {
            Schema::table('media', fn (Blueprint $table) => $table->unsignedBigInteger('made_from_id')->nullable()->index());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('media', 'made_from_id') && DB::table('media')->whereNotNull('made_from_id')->doesntExist()) {
            Schema::table('media', fn (Blueprint $table) => $table->dropIndex(['made_from_id']));
            Schema::table('media', fn (Blueprint $table) => $table->dropColumn('made_from_id'));
        }
    }
};
