<?php

namespace Tests\Feature;

use App\Models\Category;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Every main section says in its own words what it covers; a text an editor wrote is never touched. */
class SectionIntroductionsTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = '2026_12_25_000200_section_introductions.php';

    public function test_only_the_old_filler_sentence_is_replaced(): void
    {
        Category::query()->whereIn('slug', ['sports', 'health'])->delete();
        $filler = $this->category('sports');
        $filler->forceFill(['name' => 'Sports', 'description' => 'Reporting, context and perspectives on Sports.'])->save();
        $own = $this->category('health');
        $own->forceFill(['name' => 'Health', 'description' => 'Written by our editor.'])->save();

        $migration = require database_path('migrations/'.self::MIGRATION);
        $migration->up();
        $this->assertStringContainsString('Super Eagles', $filler->fresh()->description);
        $this->assertSame('Written by our editor.', $own->fresh()->description);
        $migration->down();
        $this->assertSame('Reporting, context and perspectives on Sports.', $filler->fresh()->description);
        $this->assertSame('Written by our editor.', $own->fresh()->description);
    }

    public function test_a_new_site_starts_with_the_real_texts(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->assertSame(0, Category::query()->where('description', 'like', 'Reporting, context and perspectives on%')->count());
        $texts = Category::query()->whereNull('parent_id')->whereIn('slug', ['politics', 'business', 'technology', 'africa', 'world', 'education', 'science', 'health', 'culture', 'entertainment', 'sports', 'opinion'])->pluck('description');
        $this->assertCount(12, $texts->unique());
        foreach ($texts as $text) {
            $this->assertLessThanOrEqual(160, mb_strlen($text), $text.' fits a search result');
        }
    }
}
