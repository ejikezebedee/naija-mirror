<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Commercial disclosures: sponsor name for sponsored content, and an affiliate-links flag. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('articles', function (Blueprint $table) {
            $table->string('sponsor', 120)->nullable()->after('video_url');
            $table->boolean('affiliate_links')->default(false)->after('sponsor');
        });
    }

    public function down(): void
    {
        Schema::table('articles', function (Blueprint $table) {
            $table->dropColumn(['sponsor', 'affiliate_links']);
        });
    }
};
