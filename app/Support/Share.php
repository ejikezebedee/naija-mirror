<?php

namespace App\Support;

/** Parts of an amount of money, in whole minor units and without any fraction on the way. */
final class Share
{
    /** $amount × $part / $whole, a half goes up. Also right where the product is too big for a whole number. */
    public static function part(int $amount, int $part, int $whole): int
    {
        if ($whole <= 0) {
            return 0;
        }
        [$result, $rest] = self::divide($amount, $part, $whole);

        return $result + ($rest >= $whole - $rest ? 1 : 0);
    }

    /**
     * Shares an amount out by weight. The parts together are always the whole amount: what is left over goes to those who
     * lost most to rounding, and the first of them first. Without any weight the first one gets it all.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, int>  $weights
     * @return array<TKey, int>
     */
    public static function out(int $amount, array $weights): array
    {
        $whole = array_sum($weights);
        $parts = $rests = [];
        foreach ($weights as $key => $weight) {
            [$parts[$key], $rests[$key]] = $whole > 0 ? self::divide($amount, $weight, $whole) : [0, 0];
        }
        arsort($rests);
        $left = $amount - array_sum($parts);
        foreach ($whole > 0 ? array_keys($rests) : array_slice(array_keys($parts), 0, 1) as $key) {
            $more = $whole > 0 ? min(1, $left) : $left;
            $parts[$key] += $more;
            $left -= $more;
        }

        return $parts;
    }

    /** @return array{0: int, 1: int} the whole result of $a × $b / $c, and the rest */
    private static function divide(int $a, int $b, int $c): array
    {
        [$whole, $over] = [intdiv($a, $c), $a % $c];
        $result = $rest = 0;
        for ($bit = 1 << 62; $bit > 0; $bit >>= 1) {
            $result = 2 * $result + ($rest >= $c - $rest ? 1 : 0);
            $rest = $rest >= $c - $rest ? $rest - ($c - $rest) : 2 * $rest;
            if (($b & $bit) !== 0) {
                $result += $whole + ($rest >= $c - $over ? 1 : 0);
                $rest = $rest >= $c - $over ? $rest - ($c - $over) : $rest + $over;
            }
        }

        return [$result, $rest];
    }
}
