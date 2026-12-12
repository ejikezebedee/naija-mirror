<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Global coverage (owner's request of 2026-12-11): the sections Asia and Americas (sub-sections of World, so World's
 * page keeps every world story) and the top-level section Autonomist Movements (its own hub, in the site menu).
 *
 * Additive only: a section that already exists is left as it is. down() removes only the sections this migration
 * added (recognised by their description) and only while no story or sub-section uses them, so no story loses its
 * section. Country pages need no rows: they list the stories tagged with a topic of the country's slug.
 */
return new class extends Migration
{
    private const DESCRIPTIONS = [
        'asia' => 'Direct reporting from across Asia, from local English-language outlets where possible.',
        'americas' => 'Direct reporting from North, Central and South America and the Caribbean, from local outlets where possible.',
        'autonomist-movements' => 'Neutral, sourced reporting on separatist, autonomist and self-determination movements in Africa. Inclusion is not endorsement.',
    ];

    public function up(): void
    {
        $world = DB::table('categories')->where('slug', 'world')->whereNull('parent_id')->first();
        foreach (['asia' => 'Asia', 'americas' => 'Americas'] as $slug => $name) {
            if (DB::table('categories')->where('slug', $slug)->exists()) {
                continue;
            }
            DB::table('categories')->insert([
                'name' => $name, 'slug' => $slug, 'parent_id' => $world?->id,
                'description' => self::DESCRIPTIONS[$slug],
                'position' => $world
                    ? max(200, (int) DB::table('categories')->where('parent_id', $world->id)->max('position') + 1)
                    : max(100, (int) DB::table('categories')->whereNull('parent_id')->max('position') + 1),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        if (! DB::table('categories')->where('slug', 'autonomist-movements')->exists()) {
            DB::table('categories')->insert([
                'name' => 'Autonomist Movements', 'slug' => 'autonomist-movements', 'parent_id' => null,
                'description' => self::DESCRIPTIONS['autonomist-movements'],
                'position' => max(100, (int) DB::table('categories')->whereNull('parent_id')->max('position') + 1),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        foreach (self::DESCRIPTIONS as $slug => $description) {
            $id = DB::table('categories')->where('slug', $slug)->where('description', $description)->value('id');
            if ($id && ! DB::table('articles')->where('category_id', $id)->exists() && ! DB::table('categories')->where('parent_id', $id)->exists()) {
                DB::table('categories')->where('id', $id)->delete();
            }
        }
    }
};
