<?php

namespace Tests\Unit;

use App\Support\Pdf\Pdf;
use App\Support\Pdf\TrueType;
use PHPUnit\Framework\TestCase;

/** Our own small PDF writer: one font, of which only the letters used are put in the file. */
class PdfTest extends TestCase
{
    private const FONT = __DIR__.'/../../resources/fonts/NotoSerif-Bold.ttf';

    public function test_the_font_knows_the_signs_of_our_currencies_and_nigerian_names(): void
    {
        $font = new TrueType(self::FONT);
        foreach (['₦', '€', '£', '$', '−', '’', 'ị', 'ọ', 'ụ', 'ṅ', 'ẹ', 'ṣ', 'ɓ', 'ɗ', 'ƙ', 'Ọ', 'é', 'ß'] as $letter) {
            $this->assertNotSame(0, $font->glyph(mb_ord($letter)), $letter);
        }
        $this->assertSame(0, $font->glyph(mb_ord('漢')));
        $this->assertTrue(Pdf::canDraw("Ọlá Ńgọzi\n₦1,250.50"));
        $this->assertFalse(Pdf::canDraw('漢字'));
        $this->assertFalse(Pdf::canDraw('مرحبا'));
        $this->assertFalse(Pdf::canDraw("x\u{200B}\u{1F600}"));
    }

    public function test_a_smaller_font_keeps_the_letters_used_and_is_a_whole_font(): void
    {
        $font = new TrueType(self::FONT);
        $used = [$font->glyph(65), $font->glyph(mb_ord('ị'))];
        $small = $font->subset($used);
        $this->assertLessThan(filesize(self::FONT) / 4, strlen($small));
        $path = tempnam(sys_get_temp_dir(), 'ttf');
        file_put_contents($path, $small);
        $again = TrueType::tables($small);
        $this->assertSame(['glyf', 'head', 'hhea', 'hmtx', 'loca', 'maxp'], array_values(array_diff(array_keys($again), ['cvt ', 'fpgm', 'prep'])));
        // Every table's sum, and the sum of the whole file, as the format asks.
        foreach ($again as $tag => [$sum, $offset, $length]) {
            if ($tag !== 'head') {
                $this->assertSame($sum, TrueType::sum(substr($small, $offset, $length)), $tag);
            }
        }
        $this->assertSame(0xB1B0AFBA, TrueType::sum($small));
        unlink($path);
    }

    public function test_width_and_wrapping_are_whole_numbers(): void
    {
        $pdf = new Pdf(self::FONT, 'Example');
        $this->assertIsInt($pdf->width('₦1,250.50', 10));
        $this->assertSame(0, $pdf->width('', 10));
        $this->assertGreaterThan($pdf->width('i', 10), $pdf->width('W', 10));
        $lines = $pdf->wrap('A long name of an example shirt with a very-long-word-that-does-not-fit-into-one-line-of-the-paper-at-all', 10, 12000);
        $this->assertGreaterThan(2, count($lines));
        foreach ($lines as $line) {
            $this->assertLessThanOrEqual(12000, $pdf->width($line, 10));
        }
        $this->assertSame('Alongnameofanexampleshirtwithavery-long-word-that-does-not-fit-into-one-line-of-the-paper-at-all', str_replace(' ', '', implode('', $lines)));
        $this->assertSame(['one', 'two'], $pdf->wrap("one\ntwo", 10, 12000));
    }

    public function test_the_file_has_its_places_in_order_and_one_font(): void
    {
        $pdf = new Pdf(self::FONT, 'Paper (1) \\ ₦');
        $pdf->text(5000, 5000, 'Ngọzi paid ₦1,250.50 (all) \\', 10);
        $pdf->page();
        $pdf->line(5000, 6000, 20000);
        $pdf->right(20000, 7000, '€5', 10);
        $file = $pdf->bytes();
        $this->assertStringStartsWith("%PDF-1.7\n", $file);
        $this->assertStringEndsWith("%%EOF\n", $file);
        preg_match('/startxref\n(\d+)\n/', $file, $m);
        $this->assertSame('xref', substr($file, (int) $m[1], 4));
        preg_match_all('/^(\d{10}) 00000 n $/m', $file, $places);
        foreach ($places[1] as $i => $place) {
            $this->assertStringStartsWith(($i + 1).' 0 obj', substr($file, (int) $place, 20));
        }
        $this->assertSame(1, substr_count($file, '/FontFile2'));
        $this->assertStringContainsString('/Count 2', $file);
        $this->assertStringNotContainsString('/JavaScript', $file);
        $this->assertSame($file, (function (): string {
            $again = new Pdf(self::FONT, 'Paper (1) \\ ₦');
            $again->text(5000, 5000, 'Ngọzi paid ₦1,250.50 (all) \\', 10);
            $again->page();
            $again->line(5000, 6000, 20000);
            $again->right(20000, 7000, '€5', 10);

            return $again->bytes();
        })(), 'the same content makes the same file');
    }

    public function test_another_program_reads_the_words(): void
    {
        $tool = trim((string) shell_exec(PHP_OS_FAMILY === 'Windows' ? 'where pdftotext 2>NUL' : 'command -v pdftotext 2>/dev/null'));
        if ($tool === '') {
            $this->markTestSkipped('pdftotext is not on this computer.');
        }
        $pdf = new Pdf(self::FONT, 'Example');
        $pdf->text(5000, 5000, 'Ngọzi Adébáyọ̀ paid ₦1,250.50, €5 and £3', 10);
        $path = tempnam(sys_get_temp_dir(), 'pdf');
        file_put_contents($path, $pdf->bytes());
        $read = shell_exec('pdftotext -enc UTF-8 '.escapeshellarg($path).' - 2>&1');
        unlink($path);
        $this->assertStringContainsString(\Normalizer::normalize('Ngọzi Adébáyọ̀ paid ₦1,250.50, €5 and £3'), \Normalizer::normalize((string) $read));
    }
}
