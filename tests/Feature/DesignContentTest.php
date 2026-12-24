<?php

namespace Tests\Feature;

use App\Services\Studio\DesignContent;
use App\Services\Studio\StudioFonts;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** What a customer's design may hold, and what stops it from being printed. Sizes are millimetres; the numbers are examples, not a printer's. */
class DesignContentTest extends TestCase
{
    private const STUDIO = ['areas' => ['front' => ['w' => 300, 'h' => 400, 'safe' => 10], 'back' => ['w' => 300, 'h' => 400, 'safe' => 10]],
        'min_dpi' => 150, 'min_text' => 5, 'min_line' => 0.5];

    private const FILE = '0b0c2f0e-4d38-4c0e-9f0f-2a7f6f0d1a11';

    private function clean(array $sides, array $files = []): array
    {
        return DesignContent::clean(['sides' => $sides], self::STUDIO, $files);
    }

    private function text(array $with = []): array
    {
        return $with + ['id' => 'a1', 'type' => 'text', 'x' => 150, 'y' => 200, 'r' => 0, 'o' => 1, 'text' => 'Naija', 'font' => 'serif', 'size' => 20, 'colour' => '#0a5a28', 'curve' => 0];
    }

    private function image(array $with = []): array
    {
        return $with + ['id' => 'b1', 'type' => 'image', 'x' => 150, 'y' => 200, 'w' => 100, 'h' => 100, 'r' => 0, 'o' => 1, 'file' => self::FILE, 'crop' => [0, 0, 1, 1]];
    }

    private function refuses(array $sides, array $files = []): void
    {
        try {
            $this->clean($sides, $files);
        } catch (ValidationException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('This design should have been refused: '.json_encode($sides));
    }

    /** @return list<string> */
    private function problems(array $object, array $files = []): array
    {
        return array_column(DesignContent::problems($this->clean(['front' => [$object]], $files), self::STUDIO, $files), 'problem');
    }

    public function test_only_known_fields_are_kept(): void
    {
        $kept = $this->clean(['front' => [$this->text(['onclick' => 'alert(1)', 'href' => 'https://example.com'])]]);
        $this->assertSame(['id', 'type', 'x', 'y', 'r', 'o', 'locked', 'group', 'text', 'font', 'size', 'colour', 'curve'], array_keys($kept['sides']['front'][0]));
    }

    public function test_what_does_not_belong_in_a_design_is_refused(): void
    {
        $this->refuses(['sleeve' => [$this->text()]]);
        $this->refuses(['front' => [$this->text(['type' => 'svg'])]]);
        $this->refuses(['front' => [$this->text(['colour' => 'url(https://example.com)'])]]);
        $this->refuses(['front' => [$this->text(['font' => '../../etc/passwd'])]]);
        $this->refuses(['front' => [$this->text(['x' => 'NaN'])]]);
        $this->refuses(['front' => [$this->text(['size' => 1e9])]]);
        $this->refuses(['front' => [$this->text(['text' => '  '])]]);
        $this->refuses(['front' => [$this->text(), $this->text()]]);
        $this->refuses(['front' => array_map(fn (int $n) => $this->text(['id' => 'n'.$n]), range(1, DesignContent::MOST + 1))]);
    }

    public function test_a_picture_must_be_one_of_the_customers_own(): void
    {
        $this->refuses(['front' => [$this->image()]]);
        $this->assertSame(self::FILE, $this->clean(['front' => [$this->image()]], [self::FILE => ['width' => 900, 'height' => 900]])['sides']['front'][0]['file']);
        $this->refuses(['front' => [$this->image(['crop' => [0.5, 0, 0.6, 1]])]], [self::FILE => ['width' => 900, 'height' => 900]]);
    }

    public function test_a_letter_the_font_does_not_have_is_named(): void
    {
        $this->assertSame([], StudioFonts::missing('serif', 'Ọmọ́ Igbo ṅ ₦'));
        $this->assertSame(['ṅ'], StudioFonts::missing('grotesque', 'Naija ṅ'));
        $this->assertSame(['😀'], StudioFonts::missing('serif', 'Hi 😀'));
        try {
            $this->clean(['front' => [$this->text(['font' => 'grotesque', 'text' => 'ṅ'])]]);
            $this->fail('The letter would be printed as a box.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('ṅ', $e->getMessage());
        }
    }

    public function test_resolution_counts_the_crop_and_the_printed_size(): void
    {
        // 900 pixels over 100 mm is 229 a inch; half of them over the same width is 114.
        $files = [self::FILE => ['width' => 900, 'height' => 900]];
        $this->assertSame([], $this->problems($this->image(), $files));
        $this->assertSame(['resolution'], $this->problems($this->image(['crop' => [0, 0, 0.5, 0.5]]), $files));
    }

    public function test_what_cannot_be_printed_well_is_named(): void
    {
        $this->assertSame([], $this->problems($this->text()));
        $this->assertSame(['text_size'], $this->problems($this->text(['size' => 4])));
        $line = ['id' => 'c1', 'type' => 'shape', 'shape' => 'line', 'x' => 150, 'y' => 200, 'w' => 50, 'h' => 0, 'r' => 0, 'o' => 1, 'fill' => null, 'stroke' => '#000000', 'line' => 0.2];
        $this->assertSame(['line'], $this->problems($line));
        $box = ['shape' => 'rect', 'w' => 100, 'h' => 100, 'fill' => '#000000', 'stroke' => null, 'line' => 0] + $line;
        $this->assertSame(['safe'], $this->problems(['x' => 55] + $box));
        $this->assertSame(['outside'], $this->problems(['x' => 40] + $box));
        // Turned by 45 degrees its corners reach 71 mm from the middle.
        $this->assertSame([], $this->problems(['x' => 65] + $box));
        $this->assertSame(['outside'], $this->problems(['x' => 65, 'r' => 45] + $box));
    }

    public function test_letters_whose_marks_a_font_would_print_in_the_wrong_place_are_refused(): void
    {
        // "Ọmọ́" keeps one loose accent even in its shortest spelling; only Noto Serif puts it above its letter.
        $this->refuses(['front' => [$this->text(['text' => 'Ọmọ́', 'font' => 'grotesque'])]]);
        $this->assertSame('Ọmọ́', $this->clean(['front' => [$this->text(['text' => 'Ọmọ́'])]])['sides']['front'][0]['text']);
        $this->assertSame('Ụgbọ é', $this->clean(['front' => [$this->text(['text' => 'Ụgbọ é', 'font' => 'grotesque'])]])['sides']['front'][0]['text']);
    }

    public function test_one_side_holds_a_limited_number_of_pictures(): void
    {
        $files = [self::FILE => ['width' => 900, 'height' => 900]];
        $many = fn (int $n) => array_map(fn (int $i) => $this->image(['id' => 'p'.$i]), range(1, $n));
        $this->clean(['front' => $many(DesignContent::MOST_PICTURES)], $files);
        $this->refuses(['front' => $many(DesignContent::MOST_PICTURES + 1)], $files);
    }
}
