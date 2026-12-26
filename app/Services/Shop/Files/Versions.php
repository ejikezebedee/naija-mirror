<?php

namespace App\Services\Shop\Files;

use App\Models\Product;
use App\Models\ProductFileRule;
use App\Models\ProductVersion;
use App\Models\ShopFileRight;
use App\Models\User;
use App\Services\Shop\ProductFiles;
use App\Support\Tables;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Every file a product had. The file on the product is the one that is sold; the others stay for those who bought them. */
final class Versions
{
    public const PUBLIC = 'Everyone can open this file already, as the preview or the sample. Take that away first, or choose another file.';

    public function __construct(private readonly ProductFiles $files) {}

    public static function ready(): bool
    {
        return Tables::ready('shop_file_downloads');
    }

    /** Called whenever a product is saved: a new file gets a number, and the one before it is not forgotten. */
    public static function follow(Product $product): void
    {
        if (! self::ready() || ! ($product->wasRecentlyCreated || $product->wasChanged('file_path')) || $product->isPosted()) {
            return;
        }
        $before = $product->wasRecentlyCreated ? null : $product->getOriginal('file_path');
        if (is_string($before)) {
            self::write($product, $before, (string) $product->getOriginal('file_name'), (int) $product->getOriginal('file_size'));
        }
        if ($product->file_path !== null) {
            self::write($product, $product->file_path, (string) $product->file_name, (int) $product->file_size);
        }
    }

    private static function write(Product $product, string $path, string $name, int $size): ProductVersion
    {
        return ProductVersion::query()->where('product_id', $product->id)->where('file_path', $path)->first()
            ?? ProductVersion::query()->create(['product_id' => $product->id, 'number' => 1 + (int) ProductVersion::query()->where('product_id', $product->id)->max('number'),
                'file_path' => $path, 'file_name' => $name === '' ? 'download' : $name, 'file_size' => $size, 'user_id' => auth()->id()]);
    }

    /** The version that is sold now. */
    public function current(Product $product): ?ProductVersion
    {
        if (! self::ready() || $product->file_path === null) {
            return null;
        }

        return ProductVersion::query()->where('product_id', $product->id)->where('file_path', $product->file_path)->first();
    }

    /** Whether people pay for this file: it is or was sold here, or as another product. */
    public function isSold(string $path): bool
    {
        return $this->isOneOf($path, [...Product::query()->whereNotNull('file_path')->pluck('file_path')->all(), ...(self::ready() ? ProductVersion::query()->pluck('file_path')->all() : [])]);
    }

    /**
     * Whether everyone can open this file already, as the preview or the sample of any product. Then nobody should pay for it.
     *
     * @param  string|null  $sample  the sample this product keeps; null when the same form replaces it or takes it away
     */
    public function isPublic(Product $product, string $path, ?string $sample): bool
    {
        return $this->isOneOf($path, array_filter([$sample, ...Product::query()->whereNotNull('sample_path')->when($product->exists, fn ($q) => $q->whereKeyNot($product->id))->pluck('sample_path')->all(),
            ...(self::ready() ? ProductFileRule::query()->whereNotNull('preview_path')->pluck('preview_path')->all() : [])]));
    }

    /** By the content. Only files of the same size are read, so this stays quick. @param  array<array-key, string>  $others */
    private function isOneOf(string $path, array $others): bool
    {
        foreach (array_unique($others) as $other) {
            if ($path === $other || $this->files->same($path, $other)) {
                return true;
            }
        }

        return false;
    }

    private function mustNotBePublic(Product $product, string $path, string $field): void
    {
        if ($this->isPublic($product, $path, $product->sample_path)) {
            throw ValidationException::withMessages([$field => self::PUBLIC]);
        }
    }

    /** @param  array{file_path: string, file_name: string, file_size: int}  $file */
    public function add(Product $product, array $file, ?string $label, ?string $note, bool $tell, User $user): ProductVersion
    {
        return DB::transaction(function () use ($product, $file, $label, $note, $tell, $user): ProductVersion {
            $locked = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $this->mustNotBePublic($locked, $file['file_path'], 'file_token');
            $locked->update($file);
            $version = self::write($locked, $file['file_path'], $file['file_name'], $file['file_size']);
            $version->update(['label' => $label, 'note' => $note, 'tell' => $tell, 'user_id' => $user->id]);

            return $version;
        });
    }

    /** Sells an earlier version again. */
    public function useAgain(ProductVersion $version): void
    {
        DB::transaction(function () use ($version): void {
            $product = Product::query()->whereKey($version->product_id)->lockForUpdate()->firstOrFail();
            $this->mustNotBePublic($product, $version->file_path, 'version');
            $product->update(['file_path' => $version->file_path, 'file_name' => $version->file_name, 'file_size' => $version->file_size]);
        });
    }

    public function delete(ProductVersion $version): void
    {
        DB::transaction(function () use ($version): void {
            $product = Product::query()->whereKey($version->product_id)->lockForUpdate()->firstOrFail();
            if ($product->file_path === $version->file_path) {
                throw ValidationException::withMessages(['version' => 'This is the version you sell now. Add or choose another one first.']);
            }
            if (self::isNeeded($version)) {
                throw ValidationException::withMessages(['version' => 'People bought this version without later ones, so they still need it.']);
            }
            $version->delete();
        });
        $this->files->delete($version->file_path);
    }

    public static function isNeeded(ProductVersion $version): bool
    {
        return ShopFileRight::query()->where('version_id', $version->id)->where('updates', false)->exists();
    }

    /** Every file on the disk that something still points to. @return list<string> */
    public static function paths(): array
    {
        return self::ready() ? array_values(array_filter([...ProductVersion::query()->pluck('file_path')->all(), ...ProductFileRule::query()->pluck('preview_path')->all()])) : [];
    }

    public static function uses(string $path): bool
    {
        return self::ready() && (ProductVersion::query()->where('file_path', $path)->exists() || ProductFileRule::query()->where('preview_path', $path)->exists());
    }
}
