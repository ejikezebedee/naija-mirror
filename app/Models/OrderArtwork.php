<?php

namespace App\Models;

use App\Services\Studio\DesignPrint;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

/**
 * What a customer approved, exactly as it is printed: its own copy of the design, the print sizes and the pictures.
 * Nothing changes it afterwards; a changed design needs a new approval.
 *
 * @property string $uuid
 * @property string $owner Studio::owner()
 * @property int|null $design_id
 * @property int $product_id
 * @property string $name
 * @property array{sides: array<string, list<array<string, mixed>>>} $content
 * @property array<string, array{w: int|float, h: int|float, safe: int|float}> $areas
 * @property array<string, array{path: string, sha256: string}> $files
 * @property string $sha256
 * @property \Illuminate\Support\Carbon $approved_at
 */
class OrderArtwork extends Model
{
    public const UPDATED_AT = null;

    public const DIRECTORY = 'order-artworks';

    /** What a printer gets. */
    public const TYPES = ['png' => 'image/png', 'svg' => 'image/svg+xml', 'pdf' => 'application/pdf'];

    public const DPI = 300;

    protected $fillable = ['uuid', 'owner', 'design_id', 'product_id', 'name', 'content', 'areas', 'files', 'sha256', 'approved_at'];

    protected function casts(): array
    {
        return ['content' => 'array', 'areas' => 'array', 'files' => 'array', 'approved_at' => 'datetime', 'product_id' => 'integer', 'design_id' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('An approved design never changes.'));
        static::deleting(function (OrderArtwork $artwork): void {
            if (ShopOrderItem::query()->where('artwork_id', $artwork->id)->exists()) {
                throw new LogicException('This design belongs to an order.');
            }
        });
    }

    /** @return list<string> the sides something is printed on */
    public function sides(): array
    {
        return array_keys(array_filter($this->content['sides']));
    }

    /** Whether it can still be printed on this product: its studio is open and the sizes are those of the approval. */
    public function fits(Product $product): bool
    {
        return $product->id === $this->product_id && $product->hasStudio()
            && collect($this->sides())->every(fn (string $side) => ($product->studio['areas'][$side] ?? null) == $this->areas[$side]);
    }

    /** A side as the customer approved it, small enough for a page. */
    public function picturePath(string $side): string
    {
        return self::DIRECTORY.'/'.$this->uuid.'/screen-'.$side.'.png';
    }

    public function printPath(string $side, string $type): string
    {
        return self::DIRECTORY.'/'.$this->uuid.'/print-'.$side.'.'.$type;
    }

    /** The last try to make the printer's files failed; staff are told and can try again. */
    public function hasFailed(): bool
    {
        return Storage::disk('local')->exists($this->failedPath());
    }

    public function failedPath(): string
    {
        return self::DIRECTORY.'/'.$this->uuid.'/failed.txt';
    }

    /** All files for the printer are made (MakePrintFiles). */
    public function hasPrints(): bool
    {
        return $this->sides() !== [] && collect($this->sides())->crossJoin(array_keys(self::TYPES))->every(fn (array $file) => Storage::disk('local')->exists($this->printPath(...$file)));
    }

    /**
     * @param  array<string, mixed>  $content
     * @param  array<string, mixed>  $areas
     * @param  array<string, array{path: string, sha256: string}>  $files
     */
    public static function seal(array $content, array $areas, array $files): string
    {
        $hashes = array_map(fn (array $file) => $file['sha256'], $files);
        ksort($hashes);

        // Through JSON once, as the database gives it back.
        return hash('sha256', (string) json_encode(json_decode((string) json_encode([$content, $areas, $hashes]), true)));
    }

    /** False when the record or one of its pictures is not what was approved. */
    public function isIntact(): bool
    {
        $disk = Storage::disk('local');
        foreach ($this->files as $file) {
            if (! $disk->exists($file['path']) || hash_file('sha256', $disk->path($file['path'])) !== $file['sha256']) {
                return false;
            }
        }

        return hash_equals($this->sha256, self::seal($this->content, $this->areas, $this->files));
    }

    /**
     * The printer's file of one side. Slow and large at full size: for a job, not for a page.
     *
     * @return resource
     */
    public function printFile(string $side, string $type, int $dpi = self::DPI)
    {
        if (! in_array($side, $this->sides(), true) || ! isset(self::TYPES[$type])) {
            throw new InvalidArgumentException('There is no such print file.');
        }
        if (! $this->isIntact()) {
            throw new LogicException('This is not the design the customer approved.');
        }
        $files = array_map(fn (array $file) => Storage::disk('local')->path($file['path']), $this->files);
        [$objects, $area] = [$this->content['sides'][$side], $this->areas[$side]];

        $out = tmpfile() ?: throw new RuntimeException('A print file could not be made.');
        match ($type) {
            'svg' => DesignPrint::writeSvg($out, $objects, $area, $files),
            'pdf' => fwrite($out, DesignPrint::pdf($objects, $area, $files, $dpi)),
            default => fwrite($out, DesignPrint::png($objects, $area, $files, $dpi)),
        };
        rewind($out);

        return $out;
    }
}
