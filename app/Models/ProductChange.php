<?php

namespace App\Models;

use App\Services\Shop\History;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * What one save changed in a product: field => [before, after]. How many are left has its own history (StockMovement).
 *
 * @property array<string, array{0: mixed, 1: mixed}> $fields
 * @property \Illuminate\Support\Carbon $created_at
 */
class ProductChange extends Model
{
    public const UPDATED_AT = null;

    public const FIELDS = ['name' => 'Name', 'sku' => 'Code', 'type' => 'Kind', 'price_minor' => 'Price', 'currency' => 'Currency', 'other_prices' => 'Other prices', 'summary' => 'Short line', 'description' => 'Text',
        'details' => 'Good to know', 'colour' => 'Colour', 'barcode' => 'Barcode', 'tags' => 'Tags', 'specs' => 'Product details', 'collection_id' => 'Collection', 'size_guide' => 'Size guide', 'media_id' => 'Front picture', 'pictures' => 'Other pictures',
        'design_preview' => 'Design preview note', 'buy_url' => 'Link to another site', 'position' => 'Order in the shop', 'published' => 'Shown in the shop', 'publish_at' => 'Appears on', 'archived_at' => 'Archived', 'file_path' => 'File for buyers', 'sample_path' => 'Sample', 'studio' => 'Design studio', 'related' => 'What goes with it', 'wants' => 'Pictures it waits for'];

    /** Fields short enough to show before and after. */
    private const SHORT = ['name', 'sku', 'colour', 'barcode', 'summary', 'position'];

    protected $fillable = ['user_id', 'fields'];

    protected function casts(): array
    {
        return ['fields' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Product history is append-only.'));
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function remember(Product $before, Product $after, ?User $user): void
    {
        $changes = self::between($before, $after);
        if ($changes !== []) {
            History::write(fn () => $after->history()->create(['user_id' => $user?->id, 'fields' => $changes]));
        }
    }

    /** @return array<string, array{0: mixed, 1: mixed}> empty when nothing changed */
    public static function between(Product $before, Product $after): array
    {
        $changes = [];
        foreach (array_keys(self::FIELDS) as $field) {
            $pair = array_map(fn (Product $p) => json_decode((string) json_encode($p->getAttribute($field)), true), [$before, $after]);
            if ($pair[0] !== $pair[1]) {
                $changes[$field] = $pair;
            }
        }

        // A price and its currency are always kept together.
        return isset($changes['price_minor']) || isset($changes['currency'])
            ? $changes + ['price_minor' => [$before->price_minor, $after->price_minor], 'currency' => [$before->currency, $after->currency]] : $changes;
    }

    /** @return list<string> one line for each thing that changed */
    public function lines(): array
    {
        $lines = [];
        $currency = $this->fields['currency'] ?? ['', '']; // always kept beside a price (ProductChange::between)
        foreach ($this->fields as $field => [$before, $after]) {
            $label = self::FIELDS[$field] ?? $field;
            if ($field === 'price_minor') {
                $lines[] = $label.': '.self::price($before, (string) $currency[0]).' → '.self::price($after, (string) $currency[1]);
            } elseif ($field === 'other_prices') {
                foreach (array_keys(((array) $before) + ((array) $after)) as $code) {
                    if (($before[$code] ?? null) !== ($after[$code] ?? null)) {
                        $lines[] = 'Price: '.self::price($before[$code] ?? null, (string) $code).' → '.self::price($after[$code] ?? null, (string) $code);
                    }
                }
            } elseif (is_bool($after)) {
                $lines[] = $label.': '.($after ? 'yes' : 'no');
            } elseif (in_array($field, self::SHORT, true)) {
                $lines[] = $label.': '.($before ?? 'empty').' → '.($after ?? 'empty');
            } elseif ($field !== 'currency') {
                $lines[] = $label.' changed';
            }
        }

        return $lines;
    }

    private static function price(mixed $minor, string $currency): string
    {
        return $minor === null ? 'no price' : Money::label((int) $minor, $currency);
    }
}
