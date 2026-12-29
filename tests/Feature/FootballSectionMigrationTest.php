<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Category;
use App\Support\TransferMirror;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Transfer Mirror (/football): the migration adds one section and three empty columns, and takes away only what nobody uses. */
class FootballSectionMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const COLUMNS = ['football_format', 'transfer_status', 'transfer_deal'];

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_31_0201_football_section.php');
    }

    public function test_it_waits_for_the_sport_section_and_can_run_twice(): void
    {
        $this->assertTrue(Schema::hasColumns('articles', self::COLUMNS));
        $this->assertFalse(Category::query()->where('slug', 'transfer-mirror')->exists(), 'no Sport section, so nothing to put it under');

        $sport = $this->category('sports');
        $this->migration()->up();
        $this->migration()->up();
        $section = Category::query()->where('slug', TransferMirror::SECTION)->sole();
        $this->assertSame([$sport->id, TransferMirror::NAME], [$section->parent_id, $section->name]);
        $this->assertSame([$section->id], $sport->children->pluck('id')->all());
    }

    public function test_a_section_that_is_already_there_stays_as_it_is(): void
    {
        $this->category('sports');
        $own = $this->category('transfer-mirror');
        $this->migration()->up();
        $this->assertSame([$own->name, null], [$own->fresh()->name, $own->fresh()->parent_id]);
        $this->migration()->down();
        $this->assertTrue(Category::query()->whereKey($own->id)->exists(), 'made by a person, not by the migration');
    }

    public function test_down_takes_away_only_what_no_story_uses(): void
    {
        $this->category('sports');
        $this->migration()->up();
        $section = Category::query()->where('slug', 'transfer-mirror')->sole();
        $story = $this->published($this->staff(), $section);
        DB::table('articles')->where('id', $story->id)->update(['football_format' => 'matchday']);

        $this->migration()->down();
        $this->assertTrue(Schema::hasColumns('articles', self::COLUMNS));
        $this->assertSame('matchday', DB::table('articles')->value('football_format'));
        $this->assertTrue(Category::query()->whereKey($section->id)->exists());

        DB::table('articles')->delete();
        $this->migration()->down();
        foreach (self::COLUMNS as $column) {
            $this->assertFalse(Schema::hasColumn('articles', $column), $column);
        }
        $this->assertFalse(Category::query()->where('slug', 'transfer-mirror')->exists());
        $this->migration()->down();
        $this->migration()->up();
        $this->assertTrue(Schema::hasColumns('articles', self::COLUMNS));
        $this->assertTrue(Category::query()->where('slug', 'transfer-mirror')->exists());
    }

    public function test_the_version_before_this_one_keeps_working_on_the_new_database(): void
    {
        // It knows neither the columns nor the section: it writes stories without them.
        $this->category('sports');
        $this->migration()->up();
        $id = DB::table('articles')->insertGetId(['category_id' => $this->category('business')->id, 'user_id' => $this->staff()->id, 'title' => 'Old', 'slug' => 'old', 'excerpt' => 'x', 'body' => 'x',
            'kind' => 'news', 'status' => 'draft', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNull(Article::query()->findOrFail($id)->football_format);
    }
}
