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

    /** "visits@else" is valid PHP all the same: the word "@else" stands on the page, and both halves of the choice show (home page, 2026-12-26). */
    public function test_no_template_shows_a_directive_to_the_reader(): void
    {
        $shown = [];
        foreach (Finder::create()->files()->in(resource_path('views'))->name('*.blade.php') as $file) {
            foreach (token_get_all(Blade::compileString($file->getContents())) as $token) {
                if (is_array($token) && $token[0] === T_INLINE_HTML && preg_match('/\w@(if|else|elseif|endif|foreach|endforeach|forelse|empty|endempty|endforelse|isset|endisset|unless|endunless|switch|case|break|default|endswitch|include|php)\b/', $token[1], $found)) {
                    $shown[] = $file->getRelativePathname().': '.$found[0];
                }
            }
        }

        $this->assertSame([], $shown);
    }
}
