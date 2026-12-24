<?php

namespace App\Services\Studio;

use GdImage;
use RuntimeException;

/**
 * Draws one side of a design (DesignContent::clean()) for the printer and for the picture the customer approves. The
 * browser's own drawing is only a help while designing: what is printed is always what this draws.
 */
final class DesignPrint
{
    /** From the middle of a text down to the line its letters stand on, as a part of its size: half a capital letter. */
    public const BASELINE = 0.35;

    /** Square millimetres of one side. At the printer's 300 dots per inch a drawing of this size takes 125 MB; more does not fit in the worker. */
    public const MOST_AREA = 230_000;

    /** Dots of a layer that is turned: as many as the customer's own picture can have. */
    private const LAYER = 16_000_000;

    /**
     * @param  list<array<string, mixed>>  $objects
     * @param  array{w: int|float, h: int|float, safe: int|float}  $area
     * @param  array<string, string>  $files  paths by uuid
     */
    public static function png(array $objects, array $area, array $files, int $dpi): string
    {
        return self::bytes(self::draw($objects, $area, $files, $dpi));
    }

    /**
     * @param  list<array<string, mixed>>  $objects
     * @param  array{w: int|float, h: int|float, safe: int|float}  $area
     * @param  array<string, string>  $files
     */
    public static function draw(array $objects, array $area, array $files, int $dpi): GdImage
    {
        $dot = $dpi / 25.4;
        $image = self::blank((int) round($area['w'] * $dot), (int) round($area['h'] * $dot));
        imageresolution($image, $dpi, $dpi);
        foreach ($objects as $object) {
            match ($object['type']) {
                'text' => self::text($image, $object, $dot),
                'image' => self::picture($image, $object, $dot, $files[$object['file']] ?? throw new RuntimeException('A picture of this design is missing.')),
                default => self::shape($image, $object, $dot),
            };
        }

        return $image;
    }

    /**
     * Everything is inside the file, letters and pictures too, so it looks the same on the printer's computer.
     *
     * @param  list<array<string, mixed>>  $objects
     * @param  array{w: int|float, h: int|float, safe: int|float}  $area
     * @param  array<string, string>  $files
     */
    public static function svg(array $objects, array $area, array $files): string
    {
        $out = fopen('php://memory', 'w+b') ?: throw new RuntimeException('The SVG could not be made.');
        self::writeSvg($out, $objects, $area, $files);

        return (string) stream_get_contents($out, null, 0);
    }

    /**
     * Written piece by piece: many large pictures together do not fit in the memory.
     *
     * @param  resource  $out
     * @param  list<array<string, mixed>>  $objects
     * @param  array{w: int|float, h: int|float, safe: int|float}  $area
     * @param  array<string, string>  $files
     */
    public static function writeSvg($out, array $objects, array $area, array $files): void
    {
        fwrite($out, '<svg xmlns="http://www.w3.org/2000/svg" width="'.$area['w'].'mm" height="'.$area['h'].'mm" viewBox="0 0 '.$area['w'].' '.$area['h'].'">');
        $fonts = array_unique(array_column(array_filter($objects, fn (array $object) => $object['type'] === 'text'), 'font'));
        if ($fonts !== []) {
            fwrite($out, '<style>');
            foreach ($fonts as $font) {
                fwrite($out, '@font-face{font-family:studio-'.$font.';src:url(data:font/ttf;base64,'.base64_encode((string) file_get_contents(StudioFonts::path($font))).')}');
            }
            fwrite($out, '</style>');
        }
        foreach ($objects as $object) {
            $open = '<g transform="translate('.$object['x'].' '.$object['y'].') rotate('.$object['r'].')" opacity="'.$object['o'].'">';
            fwrite($out, $open);
            if ($object['type'] === 'text') {
                $inner = '';
                foreach (self::letters($object) as [$letter, $x, $y, $turn]) {
                    $inner .= '<text transform="translate('.round($x, 4).' '.round($y, 4).') rotate('.round($turn, 4).')" font-family="studio-'.$object['font'].'" font-size="'.$object['size'].'" fill="'.$object['colour'].'" xml:space="preserve">'.htmlspecialchars($letter, ENT_XML1 | ENT_QUOTES).'</text>';
                }
            } elseif ($object['type'] === 'image') {
                fwrite($out, '<image x="'.(-$object['w'] / 2).'" y="'.(-$object['h'] / 2).'" width="'.$object['w'].'" height="'.$object['h'].'" preserveAspectRatio="none" href="data:');
                self::embed($out, $object, $files[$object['file']] ?? throw new RuntimeException('A picture of this design is missing.'));
                $inner = '"/>';
            } else {
                $look = ' fill="'.($object['fill'] ?? 'none').'"'.($object['stroke'] === null ? '' : ' stroke="'.$object['stroke'].'" stroke-width="'.$object['line'].'"').'/>';
                [$x, $y] = [$object['w'] / 2, $object['h'] / 2];
                $inner = match ($object['shape']) {
                    'ellipse' => '<ellipse rx="'.$x.'" ry="'.$y.'"'.$look,
                    'line' => '<line x1="'.-$x.'" y1="0" x2="'.$x.'" y2="0"'.$look,
                    default => '<rect x="'.-$x.'" y="'.-$y.'" width="'.$object['w'].'" height="'.$object['h'].'"'.$look,
                };
            }
            fwrite($out, $inner.'</g>');
        }
        if (! fwrite($out, '</svg>')) {
            throw new RuntimeException('The SVG could not be made.');
        }
    }

    /**
     * The customer's picture inside an SVG: the file itself, or only the chosen part of it.
     *
     * @param  resource  $out
     * @param  array<string, mixed>  $object
     */
    private static function embed($out, array $object, string $path): void
    {
        $mime = getimagesize($path)['mime'] ?? '';
        if ($object['crop'] == [0, 0, 1, 1] && in_array($mime, ['image/png', 'image/jpeg'], true)) {
            $in = fopen($path, 'rb');
        } else {
            $mime = 'image/png';
            $in = tmpfile();
            if ($in !== false && ! imagepng(self::cut($object, $path), stream_get_meta_data($in)['uri'], 6)) {
                $in = false;
            }
        }
        if ($in === false) {
            throw new RuntimeException('A picture of this design cannot be read.');
        }
        fwrite($out, $mime.';base64,');
        // Three bytes become four letters, so every piece but the last must be a multiple of three.
        while (! feof($in) && ($piece = stream_get_contents($in, 3 * 262_144)) !== false && $piece !== '') {
            fwrite($out, base64_encode($piece));
        }
        fclose($in);
    }

    /**
     * One page of the printed size with the drawing on it, see-through where nothing is.
     *
     * @param  list<array<string, mixed>>  $objects
     * @param  array{w: int|float, h: int|float, safe: int|float}  $area
     * @param  array<string, string>  $files
     */
    public static function pdf(array $objects, array $area, array $files, int $dpi): string
    {
        $image = self::draw($objects, $area, $files, $dpi);
        [$width, $height] = [imagesx($image), imagesy($image)];
        $raw = tmpfile();
        $colours = deflate_init(ZLIB_ENCODING_DEFLATE);
        $mask = deflate_init(ZLIB_ENCODING_DEFLATE);
        $dots = inflate_init(ZLIB_ENCODING_DEFLATE);
        // Through a PNG, which every PHP can write (some have no imagegd()). Without filters each row is a zero, then red, green, blue and solid.
        if ($raw === false || $colours === false || $mask === false || $dots === false || ! imagepng($image, stream_get_meta_data($raw)['uri'], 1, PNG_FILTER_NONE)) {
            throw new RuntimeException('The PDF could not be made.');
        }
        unset($image);
        $handle = fopen(stream_get_meta_data($raw)['uri'], 'rb') ?: throw new RuntimeException('The PDF could not be made.');
        // Eight bits for each of the four, not interlaced.
        if (substr((string) fread($handle, 33), 24, 5) !== "\x08\x06\0\0\0") {
            throw new RuntimeException('The PDF could not be made.');
        }
        $colourData = $maskData = $rest = '';
        [$row, $rows] = [1 + 4 * $width, 0];
        while (strlen($head = (string) fread($handle, 8)) === 8 && substr($head, 4) !== 'IEND') {
            $size = (int) (unpack('N', $head)[1] ?? 0);
            $piece = $size > 0 ? (string) stream_get_contents($handle, $size) : '';
            fseek($handle, 4, SEEK_CUR);
            if (substr($head, 4) !== 'IDAT') {
                continue;
            }
            $rest .= inflate_add($dots, $piece);
            $whole = intdiv(strlen($rest), $row);
            for ($n = 0; $n < $whole; $n++) {
                $line = substr($rest, $n * $row + 1, $row - 1);
                $colourData .= deflate_add($colours, (string) preg_replace('/(...)./s', '$1', $line), ZLIB_NO_FLUSH);
                $maskData .= deflate_add($mask, (string) preg_replace('/...(.)/s', '$1', $line), ZLIB_NO_FLUSH);
            }
            $rest = substr($rest, $whole * $row);
            $rows += $whole;
        }
        fclose($handle);
        fclose($raw);
        if ($rows !== $height) {
            throw new RuntimeException('The PDF could not be made.');
        }
        $colourData .= deflate_add($colours, '', ZLIB_FINISH);
        $maskData .= deflate_add($mask, '', ZLIB_FINISH);

        $page = array_map(fn (int|float $mm) => rtrim(rtrim(number_format($mm * 72 / 25.4, 3, '.', ''), '0'), '.'), [$area['w'], $area['h']]);
        $put = "q {$page[0]} 0 0 {$page[1]} 0 0 cm /D Do Q";
        $about = "/Type /XObject /Subtype /Image /Width {$width} /Height {$height} /BitsPerComponent 8 /Filter /FlateDecode";
        $parts = ['<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 {$page[0]} {$page[1]}] /Resources << /XObject << /D 5 0 R >> >> /Contents 4 0 R >>",
            '<< /Length '.strlen($put)." >>\nstream\n{$put}\nendstream",
            "<< {$about} /ColorSpace /DeviceRGB /SMask 6 0 R /Length ".strlen($colourData)." >>\nstream\n{$colourData}\nendstream",
            "<< {$about} /ColorSpace /DeviceGray /Length ".strlen($maskData)." >>\nstream\n{$maskData}\nendstream"];
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $places = '';
        foreach ($parts as $n => $part) {
            $places .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= ($n + 1)." 0 obj\n{$part}\nendobj\n";
        }

        return $pdf.'xref'."\n0 7\n0000000000 65535 f \n".$places."trailer\n<< /Size 7 /Root 1 0 R >>\nstartxref\n".strlen($pdf)."\n%%EOF\n";
    }

    /**
     * Where each piece of a text stands, in millimetres from its middle, before the whole text is turned. The studio's
     * page (studio.js) places letters by the same sums.
     *
     * @param  array<string, mixed>  $text
     * @return list<array{0: string, 1: float, 2: float, 3: float}> letters, x and y of their start, turn in degrees
     */
    public static function letters(array $text): array
    {
        $size = (float) $text['size'];
        [$length] = StudioFonts::measure($text['font'], $text['text'], $size);
        $base = $size * self::BASELINE;
        $angle = deg2rad(abs((float) $text['curve']));
        if ($angle < 0.01) {
            return [[$text['text'], -$length / 2, $base, 0.0]];
        }
        $up = $text['curve'] > 0 ? 1 : -1;
        $radius = $length / $angle;
        $base -= $up * $radius * (1 - cos($angle / 2)) / 2;
        preg_match_all('/\X/u', $text['text'], $m);
        $placed = [];
        $before = '';
        $from = 0.0;
        foreach ($m[0] as $letter) {
            $before .= $letter;
            [$to] = StudioFonts::measure($text['font'], $before, $size);
            $to = max($from, $to);
            $at = (($from + $to) / 2 - $length / 2) / $radius;
            $half = ($to - $from) / 2;
            $placed[] = [$letter, $radius * sin($at) - $half * cos($at), $base + $up * ($radius * (1 - cos($at)) - $half * sin($at)), $up * rad2deg($at)];
            $from = $to;
        }

        return array_values(array_filter($placed, fn (array $p) => trim($p[0]) !== ''));
    }

    /** @param  array<string, mixed>  $object */
    private static function text(GdImage $image, array $object, float $dot): void
    {
        $ink = self::ink($image, $object['colour'], $object['o']);
        [$sin, $cos] = [sin(deg2rad($object['r'])), cos(deg2rad($object['r']))];
        foreach (self::letters($object) as [$letter, $x, $y, $turn]) {
            $across = ($object['x'] + $x * $cos - $y * $sin) * $dot;
            $down = ($object['y'] + $x * $sin + $y * $cos) * $dot;
            if (imagettftext($image, $object['size'] * $dot * StudioFonts::POINT, -($object['r'] + $turn), (int) round($across), (int) round($down), $ink, StudioFonts::path($object['font']), $letter) === false) {
                throw new RuntimeException('A text could not be drawn.');
            }
        }
    }

    /** @param  array<string, mixed>  $object */
    private static function picture(GdImage $image, array $object, float $dot, string $path): void
    {
        $part = self::cut($object, $path);
        $turned = fmod($object['r'], 360) != 0;
        if (! $turned && $object['o'] == 1) {
            // Straight onto the drawing: what lies outside it costs no memory.
            [$width, $height] = [max(1, (int) round($object['w'] * $dot)), max(1, (int) round($object['h'] * $dot))];
            imagecopyresampled($image, $part, (int) round($object['x'] * $dot - $width / 2), (int) round($object['y'] * $dot - $height / 2), 0, 0, $width, $height, imagesx($part), imagesy($part));

            return;
        }
        // Turned at its printed size, or smaller when it is larger than any picture is sharp, and then drawn at its printed size.
        $scale = min(1, sqrt(self::LAYER / ($object['w'] * $dot * $object['h'] * $dot)));
        $layer = self::blank(max(1, (int) round($object['w'] * $dot * $scale)), max(1, (int) round($object['h'] * $dot * $scale)));
        imagealphablending($layer, false);
        imagecopyresampled($layer, $part, 0, 0, 0, 0, imagesx($layer), imagesy($layer), imagesx($part), imagesy($part));
        unset($part);
        if ($object['o'] < 1) {
            imagefilter($layer, IMG_FILTER_COLORIZE, 0, 0, 0, (int) round(127 * (1 - $object['o'])));
        }
        if ($turned) {
            $layer = imagerotate($layer, -$object['r'], (int) imagecolorallocatealpha($layer, 0, 0, 0, 127)) ?: throw new RuntimeException('A picture could not be turned.');
        }
        [$width, $height] = [(int) round(imagesx($layer) / $scale), (int) round(imagesy($layer) / $scale)];
        [$left, $top] = [(int) round($object['x'] * $dot - $width / 2), (int) round($object['y'] * $dot - $height / 2)];
        if ($scale === 1) {
            imagecopy($image, $layer, $left, $top, 0, 0, $width, $height);
        } else {
            imagecopyresampled($image, $layer, $left, $top, 0, 0, $width, $height, imagesx($layer), imagesy($layer));
        }
    }

    /**
     * The chosen part of the customer's picture, at its own resolution.
     *
     * @param  array<string, mixed>  $object
     */
    private static function cut(array $object, string $path): GdImage
    {
        $whole = imagecreatefromstring((string) file_get_contents($path)) ?: throw new RuntimeException('A picture of this design cannot be read.');
        imagepalettetotruecolor($whole);
        [$x, $y, $w, $h] = $object['crop'];
        [$width, $height] = [imagesx($whole), imagesy($whole)];
        $left = min($width - 1, (int) round($x * $width));
        $top = min($height - 1, (int) round($y * $height));
        $part = self::blank(max(1, min($width - $left, (int) round($w * $width))), max(1, min($height - $top, (int) round($h * $height))));
        imagealphablending($part, false);
        imagecopy($part, $whole, 0, 0, $left, $top, imagesx($part), imagesy($part));

        return $part;
    }

    /** @param  array<string, mixed>  $object */
    private static function shape(GdImage $image, array $object, float $dot): void
    {
        if ($object['shape'] === 'line') {
            $object = ['shape' => 'rect', 'h' => $object['line'], 'fill' => $object['stroke'], 'stroke' => null, 'line' => 0.0] + $object;
        }
        $reach = (int) ceil(hypot($object['w'] + $object['line'], $object['h'] + $object['line']) * $dot / 2) + 1;
        [$x, $y] = [(int) round($object['x'] * $dot), (int) round($object['y'] * $dot)];
        // Only as large as the part that lies on the drawing.
        [$left, $top] = [max(0, $x - $reach), max(0, $y - $reach)];
        [$width, $height] = [min(imagesx($image), $x + $reach) - $left, min(imagesy($image), $y + $reach) - $top];
        if ($width < 1 || $height < 1) {
            return;
        }
        $layer = self::blank($width, $height);
        // Not mixed but replaced, so the inside of a border can be cleared again.
        imagealphablending($layer, false);
        if ($object['stroke'] !== null) {
            imagefilledpolygon($layer, self::outline($object, $object['line'], $dot, $x - $left, $y - $top), self::ink($layer, $object['stroke'], $object['o']));
        }
        if ($object['stroke'] === null || min($object['w'], $object['h']) > $object['line']) {
            $inside = $object['fill'] === null ? (int) imagecolorallocatealpha($layer, 0, 0, 0, 127) : self::ink($layer, $object['fill'], $object['o']);
            imagefilledpolygon($layer, self::outline($object, -$object['line'], $dot, $x - $left, $y - $top), $inside);
        }
        imagecopy($image, $layer, $left, $top, 0, 0, $width, $height);
    }

    /**
     * @param  array<string, mixed>  $object
     * @return list<int>
     */
    private static function outline(array $object, float $more, float $dot, int $across, int $down): array
    {
        [$x, $y] = [($object['w'] + $more) / 2 * $dot, ($object['h'] + $more) / 2 * $dot];
        $corners = $object['shape'] === 'ellipse'
            ? array_map(fn (int $n) => [$x * cos($n * M_PI / 180), $y * sin($n * M_PI / 180)], range(0, 359))
            : [[-$x, -$y], [$x, -$y], [$x, $y], [-$x, $y]];
        [$sin, $cos] = [sin(deg2rad($object['r'])), cos(deg2rad($object['r']))];
        $points = [];
        foreach ($corners as [$a, $b]) {
            $points[] = (int) round($across + $a * $cos - $b * $sin);
            $points[] = (int) round($down + $a * $sin + $b * $cos);
        }

        return $points;
    }

    private static function ink(GdImage $image, string $colour, float $opacity): int
    {
        $c = (int) hexdec(substr($colour, 1));

        return (int) imagecolorallocatealpha($image, ($c >> 16) & 255, ($c >> 8) & 255, $c & 255, (int) round(127 * (1 - $opacity)));
    }

    private static function blank(int $width, int $height): GdImage
    {
        $image = imagecreatetruecolor(max(1, $width), max(1, $height)) ?: throw new RuntimeException('There is not enough memory to draw this.');
        imagealphablending($image, false);
        // Not imagefill(): that needs as much memory again.
        imagefilledrectangle($image, 0, 0, $width, $height, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagealphablending($image, true);
        imagesavealpha($image, true);

        return $image;
    }

    private static function bytes(GdImage $image): string
    {
        ob_start();
        imagesavealpha($image, true);
        imagepng($image, null, 6);

        return (string) ob_get_clean();
    }
}
