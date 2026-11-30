<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;
use ParseError;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Every Blade template must compile to valid PHP. A directive glued to a word (e.g. "scan@if(...)")
 * is not compiled by Blade while its "@endif" is, which only fails when that page is rendered —
 * this caught /admin/media/{id} returning 500 in production on 2026-11-30.
 */
class BladeTemplatesCompileTest extends TestCase
{
    public function test_every_template_compiles_to_valid_php(): void
    {
        $files = Finder::create()->files()->in(resource_path('views'))->name('*.blade.php');
        $this->assertGreaterThan(0, count($files));

        $broken = [];
        foreach ($files as $file) {
            $php = Blade::compileString($file->getContents());
            try {
                token_get_all($php, TOKEN_PARSE);
            } catch (ParseError $e) {
                $broken[] = $file->getRelativePathname().': '.$e->getMessage();
            }
        }

        $this->assertSame([], $broken, "Templates that do not compile:\n".implode("\n", $broken));
    }
}
