<?php

namespace App\Services\Studio;

use Illuminate\Validation\ValidationException;
use Normalizer;

/**
 * What a customer's design holds: per side a list of texts, pictures and shapes, bottom first. Every size is in
 * millimetres from the top left of the print area; x and y are the middle of the object. Nothing sent by the browser is
 * kept unless it is listed here, so a design never carries code, links or files of someone else.
 *
 * @phpstan-type PrintLimits array{areas: array<string, array{w: int|float, h: int|float, safe: int|float}>, min_dpi: int|float, min_text: int|float, min_line: int|float}
 * @phpstan-type Files array<string, array{width: int, height: int}>
 */
final class DesignContent
{
    /** Where a T-shirt can be printed. The owner opens the ones the printer offers. */
    public const SIDES = ['front' => 'Front', 'back' => 'Back', 'left_sleeve' => 'Left sleeve', 'right_sleeve' => 'Right sleeve', 'chest' => 'Chest', 'pocket' => 'Pocket', 'neck' => 'Neck label'];

    /** Objects on one side. */
    public const MOST = 40;

    public const MOST_LETTERS = 120;

    /** Pictures on one side: each takes the worker seconds to draw. */
    public const MOST_PICTURES = 12;

    public const SHAPES = ['rect', 'ellipse', 'line'];

    /** Problems that stop a design from being approved; the others only warn. */
    public const STOPS = ['resolution', 'text_size', 'line'];

    /**
     * @param  array<mixed>  $raw
     * @param  PrintLimits  $studio
     * @param  Files  $files  the customer's own pictures, by uuid
     * @return array{sides: array<string, list<array<string, mixed>>>}
     */
    public static function clean(array $raw, array $studio, array $files): array
    {
        $sides = [];
        foreach (is_array($raw['sides'] ?? null) ? $raw['sides'] : [] as $side => $objects) {
            $area = $studio['areas'][$side] ?? null;
            if ($area === null && isset(self::SIDES[$side])) {
                // The owner closed this side since. A page that was open still sends it.
                if ($objects === []) {
                    continue;
                }
                throw self::refuse(self::SIDES[$side].' can no longer be printed. Reload the page.');
            }
            if ($area === null || ! is_array($objects) || count($objects) > self::MOST) {
                throw self::refuse($area === null ? 'This side cannot be printed.' : 'One side holds '.self::MOST.' things at most.');
            }
            if (count(array_filter($objects, fn (mixed $object) => is_array($object) && ($object['type'] ?? null) === 'image')) > self::MOST_PICTURES) {
                throw self::refuse('One side holds '.self::MOST_PICTURES.' pictures at most.');
            }
            $reach = 2 * max($area['w'], $area['h']);
            $kept = array_map(fn (mixed $object) => self::object(is_array($object) ? $object : [], $reach, $files), array_values($objects));
            if (count(array_unique(array_column($kept, 'id'))) !== count($kept)) {
                throw self::refuse();
            }
            $sides[(string) $side] = $kept;
        }

        return ['sides' => $sides];
    }

    /**
     * A saved design without the sides the owner closed since.
     *
     * @param  array{sides: array<string, list<array<string, mixed>>>}  $content
     * @param  array<string, mixed>|null  $studio
     * @return array{sides: array<string, list<array<string, mixed>>>}
     */
    public static function open(array $content, ?array $studio): array
    {
        return ['sides' => array_intersect_key($content['sides'], $studio['areas'] ?? [])];
    }

    /**
     * @param  array{sides: array<string, list<array<string, mixed>>>}  $content
     * @param  PrintLimits  $studio
     * @param  Files  $files
     * @return list<array{side: string, id: string, problem: string}>
     */
    public static function problems(array $content, array $studio, array $files): array
    {
        $found = [];
        foreach ($content['sides'] as $side => $objects) {
            foreach ($objects as $object) {
                foreach (self::look($object, $studio['areas'][$side], $studio, $files) as $problem) {
                    $found[] = ['side' => $side, 'id' => (string) $object['id'], 'problem' => $problem];
                }
            }
        }

        return $found;
    }

    /** @param  array{sides: array<string, list<array<string, mixed>>>}  $content */
    public static function isEmpty(array $content): bool
    {
        return array_filter($content['sides']) === [];
    }

    /**
     * @param  array<string, mixed>  $object
     * @return array{0: float, 1: float} width and height before it is turned
     */
    public static function extent(array $object): array
    {
        if ($object['type'] !== 'text') {
            // Half of a border lies outside its shape.
            $border = (float) ($object['line'] ?? 0);

            return [$object['w'] + $border, $object['h'] + $border];
        }
        [$width, $above, $below] = StudioFonts::measure($object['font'], $object['text'], $object['size']);
        // The middle of a text is half a capital letter above its line, so the frame is as high on both sides as the longer one needs.
        $line = $object['size'] * DesignPrint::BASELINE;
        $height = 2 * max($above - $line, $below + $line);
        $angle = deg2rad(abs($object['curve']));
        if ($angle < 0.01) {
            return [$width, $height];
        }
        $radius = $width / $angle;
        // A letter at the end leans outwards or inwards: by its height sideways, by its width up or down.
        $lean = sin($angle / 2);
        $letter = $width / mb_strlen($object['text']);

        return [2 * ($radius + max($above, $below)) * $lean + $letter, $height + $radius * (1 - cos($angle / 2)) + 2 * $letter * $lean];
    }

    /**
     * @param  array<string, mixed>  $object
     * @param  array{w: int|float, h: int|float, safe: int|float}  $area
     * @param  PrintLimits  $studio
     * @param  Files  $files
     * @return list<string>
     */
    private static function look(array $object, array $area, array $studio, array $files): array
    {
        $problems = [];
        if ($object['type'] === 'image') {
            $file = $files[$object['file']];
            $dots = min($file['width'] * $object['crop'][2] / $object['w'], $file['height'] * $object['crop'][3] / $object['h']) * 25.4;
            if ($dots < $studio['min_dpi']) {
                $problems[] = 'resolution';
            }
        } elseif ($object['type'] === 'text') {
            if ($object['size'] < $studio['min_text']) {
                $problems[] = 'text_size';
            }
        } elseif (($object['stroke'] !== null && $object['line'] < $studio['min_line'])
            || ($object['stroke'] === null && min($object['w'], $object['h']) < $studio['min_line'])) {
            $problems[] = 'line';
        }
        [$width, $height] = self::extent($object);
        $turn = deg2rad($object['r']);
        $x = (abs($width * cos($turn)) + abs($height * sin($turn))) / 2;
        $y = (abs($width * sin($turn)) + abs($height * cos($turn))) / 2;
        $room = min($object['x'] - $x, $object['y'] - $y, $area['w'] - $object['x'] - $x, $area['h'] - $object['y'] - $y);
        if ($room < -0.01) {
            $problems[] = 'outside';
        } elseif ($room < $area['safe'] - 0.01) {
            $problems[] = 'safe';
        }

        return $problems;
    }

    /**
     * @param  array<mixed>  $raw
     * @param  Files  $files
     * @return array<string, mixed>
     */
    private static function object(array $raw, float $reach, array $files): array
    {
        $kept = ['id' => self::code($raw['id'] ?? null), 'type' => $raw['type'] ?? null,
            'x' => self::number($raw['x'] ?? null, -$reach, $reach), 'y' => self::number($raw['y'] ?? null, -$reach, $reach),
            'r' => self::number($raw['r'] ?? 0, -360, 360), 'o' => self::number($raw['o'] ?? 1, 0.05, 1),
            'locked' => ($raw['locked'] ?? false) === true, 'group' => isset($raw['group']) ? self::code($raw['group']) : null];

        return $kept + match ($kept['type']) {
            'text' => self::text($raw, $reach),
            'image' => self::image($raw, $reach, $files),
            'shape' => self::shape($raw, $reach),
            default => throw self::refuse(),
        };
    }

    /**
     * @param  array<mixed>  $raw
     * @return array<string, mixed>
     */
    private static function text(array $raw, float $reach): array
    {
        $font = $raw['font'] ?? null;
        $text = is_string($raw['text'] ?? null) ? Normalizer::normalize($raw['text'], Normalizer::FORM_C) : false;
        if (! is_string($font) || ! isset(StudioFonts::ALL[$font]) || $text === false) {
            throw self::refuse();
        }
        $text = trim((string) preg_replace('/[\s\p{C}]+/u', ' ', $text));
        if ($text === '' || mb_strlen($text) > self::MOST_LETTERS) {
            throw self::refuse($text === '' ? 'Type a text, or remove the empty one.' : 'A text can have '.self::MOST_LETTERS.' letters at most.');
        }
        if ($missing = StudioFonts::missing($font, $text)) {
            throw self::refuse(StudioFonts::ALL[$font].' does not have '.implode(' ', $missing).'. Choose another font or another letter.');
        }

        if ($font !== 'serif' && preg_match('/(\P{M}\p{M}+)/u', $text, $m)) {
            // Drawn beside the letter instead of above it: only Noto Serif says itself where its marks stand.
            throw self::refuse(StudioFonts::ALL[$font].' cannot print '.$m[1].' correctly. Choose Noto Serif for this text.');
        }

        return ['text' => $text, 'font' => $font, 'size' => self::number($raw['size'] ?? null, 1, $reach), 'colour' => self::colour($raw['colour'] ?? null), 'curve' => self::number($raw['curve'] ?? 0, -180, 180)];
    }

    /**
     * @param  array<mixed>  $raw
     * @param  Files  $files
     * @return array<string, mixed>
     */
    private static function image(array $raw, float $reach, array $files): array
    {
        $file = $raw['file'] ?? null;
        if (! is_string($file) || ! isset($files[$file])) {
            throw self::refuse('One picture is no longer here. Remove it and add it again.');
        }
        $crop = is_array($raw['crop'] ?? null) ? array_values($raw['crop']) : [0, 0, 1, 1];
        $crop = [self::number($crop[0] ?? null, 0, 0.99), self::number($crop[1] ?? null, 0, 0.99), self::number($crop[2] ?? null, 0.01, 1), self::number($crop[3] ?? null, 0.01, 1)];
        if ($crop[0] + $crop[2] > 1.0001 || $crop[1] + $crop[3] > 1.0001) {
            throw self::refuse();
        }

        return ['file' => $file, 'crop' => $crop, 'w' => self::number($raw['w'] ?? null, 1, $reach), 'h' => self::number($raw['h'] ?? null, 1, $reach)];
    }

    /**
     * @param  array<mixed>  $raw
     * @return array<string, mixed>
     */
    private static function shape(array $raw, float $reach): array
    {
        $shape = $raw['shape'] ?? null;
        $fill = isset($raw['fill']) ? self::colour($raw['fill']) : null;
        $stroke = isset($raw['stroke']) ? self::colour($raw['stroke']) : null;
        if (! in_array($shape, self::SHAPES, true) || ($fill === null && $stroke === null) || ($shape === 'line' && $stroke === null)) {
            throw self::refuse();
        }

        return ['shape' => $shape, 'w' => self::number($raw['w'] ?? null, 0.1, $reach), 'h' => $shape === 'line' ? 0.0 : self::number($raw['h'] ?? null, 0.1, $reach),
            'fill' => $shape === 'line' ? null : $fill, 'stroke' => $stroke, 'line' => $stroke === null ? 0.0 : self::number($raw['line'] ?? null, 0.01, 100)];
    }

    private static function number(mixed $value, float $least, float $most): float
    {
        if ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value) || $value < $least || $value > $most) {
            throw self::refuse();
        }

        return round((float) $value, 4);
    }

    private static function colour(mixed $value): string
    {
        return is_string($value) && preg_match('/^#[0-9a-fA-F]{6}$/D', $value) ? strtolower($value) : throw self::refuse('Choose a colour from the list.');
    }

    private static function code(mixed $value): string
    {
        return is_string($value) && preg_match('/^[a-zA-Z0-9-]{1,40}$/D', $value) ? $value : throw self::refuse();
    }

    private static function refuse(string $message = 'Something in this design cannot be saved. Reload the page and try again.'): ValidationException
    {
        return ValidationException::withMessages(['design' => $message]);
    }
}
