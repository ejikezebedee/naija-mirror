<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The Elections section (slug `elections`, under Politics), which the elections hub (config/hubs.php) and its explainer
 * drafts (docs/newsroom/hub-drafts) are filed in. Until now only DatabaseSeeder's sample data created it, so a site
 * without the seeder had no Elections section and the hub's first rule could never match.
 *
 * The rows repeat the seeder's exactly (name, slug, description, position, parent), so this changes nothing where the
 * seeder has run. Politics is created the same way only if it is missing too.
 *
 * Safe on production: additive and idempotent (a section that already exists is left exactly as it is). down() does
 * nothing: the rows cannot be told apart from the seeder's, and removing a section could orphan stories.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('categories')->where('slug', 'elections')->exists()) {
            return;
        }
        if (! DB::table('categories')->where('slug', 'politics')->exists()) {
            DB::table('categories')->insert([
                'name' => 'Politics', 'slug' => 'politics', 'parent_id' => null,
                'description' => 'Reporting, context and perspectives on Politics.', 'position' => 0,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('categories')->insert([
            'name' => 'Elections', 'slug' => 'elections',
            'parent_id' => DB::table('categories')->where('slug', 'politics')->value('id'),
            'description' => 'Political coverage: Elections.', 'position' => 24,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
