<?php

namespace App\Services\Shop\Finance;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Carbon;

/** Who sells, for the invoices. Only the owner and a tax adviser know it: the site fills in nothing and guesses nothing. */
final class Seller
{
    private const KEY = 'shop.seller';

    /** What is printed: the field, its name on the page, and whether an invoice needs it. */
    public const FIELDS = ['name' => ['Your name or the name of your company', true], 'street' => ['Street and house number', true], 'city' => ['Postcode and town', true], 'country' => ['Country', true],
        'email' => ['Email for questions about the bill (optional)', false], 'tax_number' => ['Your tax number', false], 'register' => ['Company register and number (optional)', false],
        'no_tax_note' => ['The words for a sale without tax, from your tax adviser', false], 'footer' => ['Anything else at the end of the paper (optional)', false]];

    /** @return array<string, string> only what is filled in */
    public function details(): array
    {
        $kept = Setting::get(self::KEY, []);

        return array_filter(array_map(strval(...), array_intersect_key(is_array($kept) ? $kept : [], self::FIELDS)), fn (string $v) => $v !== '');
    }

    /** @return list<string> what an invoice needs and nobody typed yet, in plain words */
    public function missing(): array
    {
        return self::gaps($this->details(), $this->kept('confirmed') === '1');
    }

    /**
     * @param  array<string, string>  $has
     * @return list<string>
     */
    private static function gaps(array $has, bool $confirmed): array
    {
        $words = ['name' => 'your name or the name of your company', 'street' => 'your street and house number', 'city' => 'your postcode and town', 'country' => 'your country'];
        $gaps = array_values(array_diff_key($words, $has));
        if (! isset($has['tax_number']) && ! isset($has['no_tax_note'])) {
            $gaps[] = 'your tax number, or the words for a sale without tax';
        }

        return $confirmed ? $gaps : [...$gaps, 'your yes that the details are right'];
    }

    /** Since when everything is there without a break. Sales paid from then on get an invoice by themselves. */
    public function since(): ?Carbon
    {
        $last = $this->spans()[count($this->spans()) - 1] ?? null;

        return $last === null || $last[1] !== null || $this->missing() !== [] ? null : $last[0];
    }

    /**
     * All the times when everything was there. A sale paid in one of them keeps its right to an invoice, also when something was
     * taken out later: it gets the invoice when everything is there again.
     *
     * @return list<array{0: Carbon, 1: Carbon|null}> from and until, oldest first; the last one may still go on
     */
    public function spans(): array
    {
        $kept = Setting::get(self::KEY, []);

        return array_values(array_map(fn (array $span) => [Carbon::parse($span[0]), $span[1] === null ? null : Carbon::parse($span[1])], is_array($kept) && is_array($kept['spans'] ?? null) ? $kept['spans'] : []));
    }

    public function covers(?Carbon $paid): bool
    {
        return $paid !== null && collect($this->spans())->contains(fn (array $span) => $paid >= $span[0] && ($span[1] === null || $paid <= $span[1]));
    }

    /** @param  array<string, mixed>  $typed */
    public function save(array $typed, User $user): void
    {
        $new = [];
        foreach (array_keys(self::FIELDS) as $field) {
            $new[$field] = trim((string) ($typed[$field] ?? ''));
        }
        $confirmed = ! empty($typed['confirmed']);
        $whole = self::gaps(array_filter($new, fn (string $v) => $v !== ''), $confirmed) === [];
        $spans = array_map(fn (array $span) => [$span[0]->toDateTimeString(), $span[1]?->toDateTimeString()], $this->spans());
        $last = count($spans) - 1;
        $open = $last >= 0 && $spans[$last][1] === null;
        if ($whole && ! $open) {
            $spans[] = [now()->toDateTimeString(), null];
        } elseif (! $whole && $open) {
            $spans[$last][1] = now()->toDateTimeString();
        }
        Setting::put(self::KEY, $new + ['confirmed' => $confirmed ? '1' : '', 'spans' => $spans], $user->id);
    }

    private function kept(string $key): string
    {
        $kept = Setting::get(self::KEY, []);

        return is_array($kept) ? (string) ($kept[$key] ?? '') : '';
    }
}
