<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Igbo News (owner's request of 2026-12-12, docs/newsroom/IGBO-DESK.md): the top-level section `igbo`, its six
 * sub-sections, and the seven topics that cross-list a story from another section onto an Igbo page
 * (App\Support\IgboSection). The names repeat config/igbo.php on purpose, so that later edits to the config cannot
 * change what this migration did; a test keeps the two in step.
 *
 * Safe on production: additive and idempotent (a section or topic that already exists is left exactly as it is).
 * down() removes only rows this migration added (recognised by their description) and only while nothing uses them:
 * no story in a section, no sub-section under it, no story carrying a topic.
 */
return new class extends Migration
{
    private const SECTION = ['igbo', 'Igbo News', 'News about Ndigbo at home and abroad: Igbo politics and Ohanaeze, the courts, heritage, culture and festivals, the five South-East states and the diaspora.'];

    /** slug => [name, description] */
    private const SUBSECTIONS = [
        'igbo-politics' => ['Ohanaeze & Igbo politics', 'Ohanaeze Ndigbo, Igbo political leaders and the South-East in national politics.'],
        'igbo-courts' => ['Courts & justice', 'Court cases and justice in and about the South-East, reported from court records and reliable outlets.'],
        'igbo-heritage' => ['Heritage & history', 'News about Igbo heritage and history: Igbo-Ukwu, the Nri Kingdom, Lejja and new research.'],
        'igbo-culture' => ['Culture & festivals', 'Igbo language, arts and festivals such as the New Yam festival and Ofala.'],
        'south-east' => ['South-East states', 'News from Anambra, Enugu, Imo, Abia and Ebonyi states.'],
        'igbo-diaspora' => ['Diaspora', 'Ndigbo in other Nigerian states and abroad.'],
    ];

    /** topic slug => name (each name slugs to its slug, so an editor typing the name gets this topic) */
    private const TOPICS = [
        'igbo' => 'Igbo',
        'igbo-politics' => 'Igbo politics',
        'igbo-courts' => 'Igbo courts',
        'igbo-heritage' => 'Igbo heritage',
        'igbo-culture' => 'Igbo culture',
        'south-east' => 'South-East',
        'igbo-diaspora' => 'Igbo diaspora',
    ];

    private const TOPIC_DESCRIPTION = 'Cross-lists a story on the Igbo News section (added by the Igbo desk migration).';

    public function up(): void
    {
        [$slug, $name, $description] = self::SECTION;
        if (! DB::table('categories')->where('slug', $slug)->exists()) {
            DB::table('categories')->insert([
                'name' => $name, 'slug' => $slug, 'parent_id' => null, 'description' => $description,
                'position' => max(100, (int) DB::table('categories')->whereNull('parent_id')->max('position') + 1),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $parent = DB::table('categories')->where('slug', $slug)->value('id');

        $position = 300;
        foreach (self::SUBSECTIONS as $childSlug => [$childName, $childDescription]) {
            $position++;
            if (DB::table('categories')->where('slug', $childSlug)->exists()) {
                continue;
            }
            DB::table('categories')->insert([
                'name' => $childName, 'slug' => $childSlug, 'parent_id' => $parent, 'description' => $childDescription,
                'position' => $position, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        foreach (self::TOPICS as $topicSlug => $topicName) {
            if (! DB::table('tags')->where('slug', $topicSlug)->exists()) {
                DB::table('tags')->insert([
                    'name' => $topicName, 'slug' => $topicSlug, 'description' => self::TOPIC_DESCRIPTION,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        foreach (self::TOPICS as $topicSlug => $topicName) {
            $id = DB::table('tags')->where('slug', $topicSlug)->where('description', self::TOPIC_DESCRIPTION)->value('id');
            if ($id && ! DB::table('article_tag')->where('tag_id', $id)->exists()) {
                DB::table('tags')->where('id', $id)->delete();
            }
        }

        // Sub-sections first, so the section can go once it has none left.
        $sections = self::SUBSECTIONS + [self::SECTION[0] => [self::SECTION[1], self::SECTION[2]]];
        foreach ($sections as $slug => [, $description]) {
            $id = DB::table('categories')->where('slug', $slug)->where('description', $description)->value('id');
            if ($id && ! DB::table('articles')->where('category_id', $id)->exists() && ! DB::table('categories')->where('parent_id', $id)->exists()) {
                DB::table('categories')->where('id', $id)->delete();
            }
        }
    }
};
