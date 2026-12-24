<?php

namespace Tests\Feature;

use App\Services\Studio\DesignContent;
use App\Services\Studio\DesignPrint;
use GdImage;
use Tests\TestCase;

/** The files a printer gets, drawn on the server from the saved design. */
class DesignPrintTest extends TestCase
{
    private const AREA = ['w' => 100, 'h' => 50, 'safe' => 5];

    private string $picture = '';

    protected function setUp(): void
    {
        parent::setUp();
        // Left half red, right half blue.
        $image = imagecreatetruecolor(200, 100);
        imagefilledrectangle($image, 0, 0, 99, 99, 0xFF0000);
        imagefilledrectangle($image, 100, 0, 199, 99, 0x0000FF);
        $this->picture = (string) tempnam(sys_get_temp_dir(), 'design');
        imagepng($image, $this->picture);
    }

    protected function tearDown(): void
    {
        unlink($this->picture);
        parent::tearDown();
    }

    private function box(array $with = []): array
    {
        return $with + ['id' => 'c', 'type' => 'shape', 'shape' => 'rect', 'x' => 50.0, 'y' => 25.0, 'w' => 20.0, 'h' => 10.0, 'r' => 0.0, 'o' => 1.0, 'fill' => '#0a5a28', 'stroke' => null, 'line' => 0.0];
    }

    private function image(array $with = []): array
    {
        return $with + ['id' => 'b', 'type' => 'image', 'x' => 50.0, 'y' => 25.0, 'w' => 40.0, 'h' => 20.0, 'r' => 0.0, 'o' => 1.0, 'file' => 'f', 'crop' => [0.0, 0.0, 1.0, 1.0]];
    }

    private function text(array $with = []): array
    {
        return $with + ['id' => 'a', 'type' => 'text', 'x' => 50.0, 'y' => 25.0, 'r' => 0.0, 'o' => 1.0, 'text' => 'NAIJA', 'font' => 'serif', 'size' => 12.0, 'colour' => '#0a5a28', 'curve' => 0.0];
    }

    private function draw(array ...$objects): GdImage
    {
        $image = imagecreatefromstring(DesignPrint::png(array_values($objects), self::AREA, ['f' => $this->picture], 254));
        $this->assertInstanceOf(GdImage::class, $image);

        return $image;
    }

    /** Colour and how see-through (0 to 127) at a place in millimetres: 254 dots an inch are ten a millimetre. */
    private function at(GdImage $image, float $x, float $y): array
    {
        $c = imagecolorat($image, (int) ($x * 10), (int) ($y * 10));

        return [$c & 0xFFFFFF, ($c >> 24) & 0x7F];
    }

    public function test_the_picture_has_the_printed_size_and_an_empty_background(): void
    {
        $image = $this->draw($this->box());
        $this->assertSame([1000, 500, [254, 254]], [imagesx($image), imagesy($image), imageresolution($image)]);
        $this->assertSame(127, $this->at($image, 1, 1)[1]);
        $this->assertSame([0x0A5A28, 0], $this->at($image, 50, 25));
        $this->assertSame([0x0A5A28, 0], $this->at($image, 41, 21));
        $this->assertSame(127, $this->at($image, 39, 25)[1]);
    }

    public function test_turned_cropped_and_see_through_pictures(): void
    {
        $image = $this->draw($this->image());
        $this->assertSame([[0xFF0000, 0], [0x0000FF, 0]], [$this->at($image, 35, 25), $this->at($image, 65, 25)]);
        // A quarter turn clockwise puts the left side on top.
        $image = $this->draw($this->image(['r' => 90.0]));
        $this->assertSame([[0xFF0000, 0], [0x0000FF, 0]], [$this->at($image, 50, 10), $this->at($image, 50, 40)]);
        $image = $this->draw($this->image(['crop' => [0.5, 0.0, 0.5, 1.0]]));
        $this->assertSame([0x0000FF, 0], $this->at($image, 35, 25));
        $this->assertEqualsWithDelta(64, $this->at($this->draw($this->image(['o' => 0.5])), 35, 25)[1], 2);
    }

    public function test_a_border_leaves_the_inside_empty_and_later_objects_lie_on_top(): void
    {
        $ring = $this->box(['shape' => 'ellipse', 'w' => 40.0, 'h' => 40.0, 'fill' => null, 'stroke' => '#ff0000', 'line' => 2.0]);
        $image = $this->draw($ring);
        $this->assertSame([127, [0xFF0000, 0]], [$this->at($image, 50, 25)[1], $this->at($image, 50, 5)]);
        $this->assertSame(0x0A5A28, $this->at($this->draw($this->image(), $this->box()), 50, 25)[0]);
        $line = $this->box(['shape' => 'line', 'w' => 40.0, 'h' => 0.0, 'fill' => null, 'stroke' => '#ff0000', 'line' => 2.0, 'r' => 90.0]);
        $this->assertSame([[0xFF0000, 0], 127], [$this->at($this->draw($line), 50, 8), $this->at($this->draw($line), 35, 25)[1]]);
    }

    /** @return array{0: float, 1: float, 2: float, 3: float} left, top, right and bottom of what is drawn, in millimetres */
    private function drawn(GdImage $image): array
    {
        $xs = $ys = [];
        for ($y = 0; $y < imagesy($image); $y += 2) {
            for ($x = 0; $x < imagesx($image); $x += 2) {
                if (((imagecolorat($image, $x, $y) >> 24) & 0x7F) < 60) {
                    $xs[] = $x / 10;
                    $ys[] = $y / 10;
                }
            }
        }
        $this->assertNotSame([], $xs, 'nothing was drawn');

        return [min($xs), min($ys), max($xs), max($ys)];
    }

    public function test_text_stands_in_its_middle_also_when_turned_or_curved(): void
    {
        // Curved downwards, the letters at the ends lean inwards and are less high than the one in the middle: a quarter of the size lower.
        foreach ([[[], 2.5], [['r' => 90.0, 'text' => 'NAI'], 2.5], [['curve' => 120.0], 2.5], [['curve' => -120.0], 3.0]] as [$with, $near]) {
            [$left, $top, $right, $bottom] = $this->drawn($this->draw($this->text($with)));
            $this->assertEqualsWithDelta(50, ($left + $right) / 2, 1.5, json_encode($with));
            $this->assertEqualsWithDelta(25, ($top + $bottom) / 2, $near, json_encode($with));
        }
        [, $top, , $bottom] = $this->drawn($this->draw($this->text()));
        [, $curvedTop, , $curvedBottom] = $this->drawn($this->draw($this->text(['curve' => 120.0])));
        $this->assertGreaterThan($bottom - $top + 3, $curvedBottom - $curvedTop);
        // An arch: its middle is above its ends.
        $arch = $this->drawn(imagecrop($this->draw($this->text(['curve' => 120.0])), ['x' => 480, 'y' => 0, 'width' => 40, 'height' => 500]));
        $this->assertLessThan(25, ($arch[1] + $arch[3]) / 2);
    }

    public function test_letters_on_a_curve_keep_the_space_the_font_gives_them(): void
    {
        // "Ni" on an almost flat curve: a column without ink stays between the two, as in the straight text.
        foreach ([0.0, 2.0] as $curve) {
            $image = $this->draw($this->text(['text' => 'Ni', 'font' => 'grotesque', 'size' => 40.0, 'curve' => $curve]));
            $columns = [];
            for ($x = 0; $x < 1000; $x++) {
                $ink = false;
                for ($y = 0; $y < 500 && ! $ink; $y++) {
                    $ink = ((imagecolorat($image, $x, $y) >> 24) & 0x7F) < 100;
                }
                $columns[] = $ink ? 'x' : '.';
            }
            $this->assertMatchesRegularExpression('/x\.{15,}x/', trim(implode('', $columns), '.'), 'curve '.$curve);
        }
    }

    public function test_nothing_is_drawn_outside_the_frame_that_the_warnings_use(): void
    {
        foreach (['NAIJA', 'gypq', 'Ọmọ́ Ụgbọ', 'l', 'WWW'] as $text) {
            foreach ([0.0, 60.0, 180.0, -60.0, -180.0] as $curve) {
                $object = $this->text(['text' => $text, 'curve' => $curve, 'size' => 10.0]);
                [$width, $height] = DesignContent::extent($object);
                [$left, $top, $right, $bottom] = $this->drawn($this->draw($object));
                $what = $text.' '.$curve;
                $this->assertGreaterThanOrEqual(50 - $width / 2 - 0.3, $left, $what);
                $this->assertLessThanOrEqual(50 + $width / 2 + 0.3, $right, $what);
                $this->assertGreaterThanOrEqual(25 - $height / 2 - 0.3, $top, $what);
                $this->assertLessThanOrEqual(25 + $height / 2 + 0.3, $bottom, $what);
            }
        }
    }

    public function test_the_svg_and_the_pdf_have_the_same_size_and_no_code(): void
    {
        $objects = [$this->image(), $this->box(), $this->text(['text' => 'A < B & "C"', 'curve' => 60.0])];
        $svg = DesignPrint::svg($objects, self::AREA, ['f' => $this->picture]);
        $xml = simplexml_load_string($svg);
        $this->assertNotFalse($xml);
        $this->assertSame(['100mm', '50mm', '0 0 100 50'], [(string) $xml['width'], (string) $xml['height'], (string) $xml['viewBox']]);
        $this->assertDoesNotMatchRegularExpression('/<script|\son\w+=|(href|src)="(?!data:image\/(?:png|jpeg);base64,|#)|url\((?!data:font)/i', $svg);

        $pdf = DesignPrint::pdf($objects, self::AREA, ['f' => $this->picture], 100);
        $this->assertStringStartsWith('%PDF-1.4', $pdf);
        $this->assertStringContainsString('/MediaBox [0 0 283.465 141.732]', $pdf);
        $this->assertStringContainsString('/SMask', $pdf);
        $this->assertStringEndsWith("%%EOF\n", $pdf);
        preg_match('/startxref\n(\d+)\n/', $pdf, $m);
        $this->assertSame('xref', substr($pdf, (int) $m[1], 4));
    }

    public function test_objects_far_larger_than_the_print_area_need_no_more_memory_than_the_worker_has(): void
    {
        $area = ['w' => 300, 'h' => 400, 'safe' => 10];
        $photo = imagecreatetruecolor(4600, 3450);
        imagefilledrectangle($photo, 0, 0, 2299, 3449, 0xFF0000);
        imagejpeg($photo, $this->picture, 90);
        unset($photo);
        $huge = [$this->box(['x' => 150.0, 'y' => 200.0, 'w' => 800.0, 'h' => 800.0, 'r' => 30.0]), $this->image(['x' => 150.0, 'y' => 200.0, 'w' => 800.0, 'h' => 600.0, 'r' => 45.0]), $this->image(['x' => 150.0, 'y' => 200.0, 'w' => 800.0, 'h' => 600.0])];
        foreach ($huge as $object) {
            memory_reset_peak_usage();
            $before = memory_get_usage();
            $image = DesignPrint::draw([$object], $area, ['f' => $this->picture], 300);
            $this->assertLessThan(420 * 1024 * 1024, memory_get_peak_usage() - $before, $object['type'].' '.$object['r']);
            $this->assertSame(0, (imagecolorat($image, 1772, 2362) >> 24) & 0x7F);
            unset($image);
        }
    }

    public function test_a_large_picture_is_drawn_the_same_turned_or_not(): void
    {
        // Twice as wide as the area: the left edge of what is seen lies in the red half, the right edge in the blue one.
        foreach ([0.0, 180.0] as $turn) {
            $image = $this->draw($this->image(['w' => 200.0, 'h' => 100.0, 'r' => $turn]));
            $found = [$this->at($image, 10, 25)[0], $this->at($image, 90, 25)[0]];
            $this->assertSame($turn === 0.0 ? [0xFF0000, 0x0000FF] : [0x0000FF, 0xFF0000], $found);
        }
        $this->assertSame(0xFF0000, $this->at($this->draw($this->image(['w' => 40.0, 'h' => 40.0, 'r' => 90.0])), 50, 10)[0]);
    }

    public function test_the_pdf_holds_the_same_dots_as_the_picture(): void
    {
        $objects = [$this->image(), $this->box(['x' => 20.0, 'o' => 0.5]), $this->text(['y' => 42.0])];
        $image = DesignPrint::draw($objects, self::AREA, ['f' => $this->picture], 100);
        $pdf = DesignPrint::pdf($objects, self::AREA, ['f' => $this->picture], 100);
        $this->assertSame(3, preg_match_all('/\/Length (\d+) >>\nstream\n/', $pdf, $m, PREG_OFFSET_CAPTURE));
        [$colours, $mask] = array_map(fn (int $n) => (string) zlib_decode(substr($pdf, $m[0][$n][1] + strlen($m[0][$n][0]), (int) $m[1][$n][0])), [1, 2]);
        $width = imagesx($image);
        $this->assertSame([3 * $width * imagesy($image), $width * imagesy($image)], [strlen($colours), strlen($mask)]);
        foreach ([[35, 25], [65, 25], [20, 25], [2, 2], [50, 42]] as [$x, $y]) {
            [$x, $y] = [(int) ($x / 25.4 * 100), (int) ($y / 25.4 * 100)];
            $dot = imagecolorat($image, $x, $y);
            $this->assertEqualsWithDelta(255 - (($dot >> 24) & 0x7F) * 255 / 127, ord($mask[$y * $width + $x]), 1.5);
            if ((($dot >> 24) & 0x7F) < 127) {
                $this->assertSame(sprintf('%06x', $dot & 0xFFFFFF), bin2hex(substr($colours, 3 * ($y * $width + $x), 3)));
            }
        }
    }
}
