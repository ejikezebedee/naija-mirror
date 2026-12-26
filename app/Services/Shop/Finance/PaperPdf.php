<?php

namespace App\Services\Shop\Finance;

use App\Models\ShopDocument;
use App\Support\Money;
use App\Support\Pdf\Pdf;
use Illuminate\Support\Carbon;

/** Draws a paper from its frozen content. The same content gives the same file. */
final class PaperPdf
{
    private const LEFT = 5600;

    private const RIGHT = 53900;

    private const BOTTOM = 78000;

    private Pdf $pdf;

    private int $y = 6500;

    /** Whether our font has every letter that is on it. */
    public static function can(ShopDocument $paper): bool
    {
        $texts = [];
        $content = $paper->content ?? [];
        array_walk_recursive($content, function (mixed $value) use (&$texts): void {
            $texts[] = (string) $value;
        });

        return Pdf::canDraw(implode('', $texts).config('app.name'));
    }

    public function draw(ShopDocument $paper): string
    {
        $c = $paper->content ?? throw new \LogicException('The content is gone.');
        $this->pdf = new Pdf(Pdf::ourFont(), $paper->label().' '.($c['number'] ?? $c['order']));
        $this->write((string) config('app.name'), 16);
        $this->y += 1200;
        $this->write($paper->label(), 20);
        $this->y += 500;
        foreach (self::facts($c) as [$name, $value]) {
            $this->write($name.': '.$value, 10);
        }
        if ($c['number'] === null) {
            $this->write('This is not an invoice.', 10);
        }
        $this->y += 1000;
        $top = $this->y;
        if ($c['seller'] !== []) {
            $this->write('Sold by', 9, self::LEFT, 24500);
            foreach (self::sellerLines($c['seller']) as $line) {
                $this->write($line, 10, self::LEFT, 24500);
            }
        }
        [$left, $this->y] = [$this->y, $top];
        $x = $c['seller'] !== [] ? 31000 : self::LEFT;
        $this->write('For', 9, $x);
        foreach ([...$c['buyer'], $c['email']] as $line) {
            $this->write($line, 10, $x);
        }
        $this->y = max($left, $this->y) + 1400;
        $this->row('What', 'Pieces', 'Each', 'Total', 9);
        foreach ($c['lines'] as [$name, $quantity, $unit, $total]) {
            $this->row($name, (string) $quantity, Money::label($unit, $c['currency']), Money::label($total, $c['currency']));
        }
        foreach ($c['extras'] as [$name, $minor]) {
            $this->row($name, '', '', $minor === 0 ? 'Free' : Money::signed($minor, $c['currency']));
        }
        foreach (self::sums($c) as [$name, $minor]) {
            $this->row($name, '', '', Money::label($minor, $c['currency']));
        }
        $this->y += 800;
        foreach (array_filter([$c['note'], $c['seller']['footer'] ?? null]) as $text) {
            $this->write($text, 10);
            $this->y += 500;
        }

        return $this->pdf->bytes();
    }

    /**
     * @param  array<string, mixed>  $c
     * @return list<array{0: string, 1: string}>
     */
    public static function facts(array $c): array
    {
        $day = fn (string $d): string => Carbon::parse($d)->format('j F Y');

        return array_values(array_filter([$c['number'] === null ? null : ['Number', $c['number']], ['Date', $day($c['issued_on'])], $c['corrects'] === null ? null : ['For invoice', $c['corrects']['number'].' of '.$day($c['corrects']['issued_on'])],
            ['Order', $c['order']], ['Paid on', $day($c['paid_on'])]]));
    }

    /**
     * @param  array<string, mixed>  $c
     * @return list<array{0: string, 1: int}>
     */
    public static function sums(array $c): array
    {
        $back = in_array($c['kind'], [ShopDocument::REFUND_NOTE, ShopDocument::CREDIT_NOTE, ShopDocument::CANCELLATION], true);

        return [...($c['tax'] === null ? [] : [['Without tax', $c['tax']['net']], ['Tax '.self::percent($c['tax']['rate']), $c['tax']['minor']]]), [$back ? 'Given back' : 'Paid', $c['total']]];
    }

    /**
     * @param  array<string, string>  $seller
     * @return list<string>
     */
    public static function sellerLines(array $seller): array
    {
        return array_values(array_filter([$seller['name'] ?? '', $seller['street'] ?? '', $seller['city'] ?? '', $seller['country'] ?? '', $seller['email'] ?? '', isset($seller['tax_number']) ? 'Tax number: '.$seller['tax_number'] : '', $seller['register'] ?? '']));
    }

    /** 750 is "7.5%". */
    public static function percent(int $hundredths): string
    {
        return rtrim(rtrim(intdiv($hundredths, 100).'.'.str_pad((string) ($hundredths % 100), 2, '0', STR_PAD_LEFT), '0'), '.').'%';
    }

    private function write(string $text, int $size, int $x = self::LEFT, ?int $wide = null): void
    {
        foreach ($this->pdf->wrap($text, $size, $wide ?? self::RIGHT - $x) as $line) {
            $this->room($size * 145);
            $this->y += $size * 145;
            $this->pdf->text($x, $this->y, $line, $size);
        }
    }

    private function row(string $what, string $pieces, string $each, string $total, int $size = 10): void
    {
        $lines = $this->pdf->wrap($what, $size, 24000);
        $this->room($size * 145 * count($lines) + 700);
        foreach ($lines as $i => $line) {
            $this->y += $size * 145;
            $this->pdf->text(self::LEFT, $this->y, $line, $size);
            if ($i === 0) {
                $this->pdf->right(35000, $this->y, $pieces, $size);
                $this->pdf->right(44500, $this->y, $each, $size);
                $this->pdf->right(self::RIGHT, $this->y, $total, $size);
            }
        }
        $this->y += 550;
        $this->pdf->line(self::LEFT, $this->y, self::RIGHT);
    }

    private function room(int $needed): void
    {
        if ($this->y + $needed > self::BOTTOM) {
            $this->pdf->page();
            $this->y = 5000;
        }
    }
}
