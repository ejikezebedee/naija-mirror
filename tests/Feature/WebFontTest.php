<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

/** The headline font readers download is the same font as the .ttf (which the design studio needs), packed as WOFF. */
class WebFontTest extends TestCase
{
    public function test_the_packed_font_holds_the_same_tables_in_about_half_the_size(): void
    {
        $dir = dirname(__DIR__, 2).'/public/assets/';
        $ttf = (string) file_get_contents($dir.'fonts/bricolage-bold.ttf');
        $woff = (string) file_get_contents($dir.'fonts/bricolage-bold.woff');
        $this->assertSame('wOFF', substr($woff, 0, 4));
        $this->assertLessThan(strlen($ttf) * 0.6, strlen($woff));
        $count = unpack('n', $ttf, 4)[1];
        $this->assertSame($count, unpack('n', $woff, 12)[1]);
        for ($i = 0; $i < $count; $i++) {
            $a = unpack('a4tag/Nsum/Noffset/Nlength', $ttf, 12 + 16 * $i);
            $b = unpack('a4tag/Noffset/Npacked/Nlength/Nsum', $woff, 44 + 20 * $i);
            $data = substr($woff, $b['offset'], $b['packed']);
            $this->assertSame(substr($ttf, $a['offset'], $a['length']), $b['packed'] < $b['length'] ? gzuncompress($data) : $data, $a['tag']);
        }
        $css = (string) file_get_contents($dir.'network.css');
        $this->assertStringContainsString('src:url(fonts/bricolage-bold.woff) format("woff")', $css);
    }
}
