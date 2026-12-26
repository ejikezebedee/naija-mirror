<?php

namespace App\Services\Studio;

use App\Models\Design;
use App\Models\DesignFile;
use App\Models\OrderArtwork;
use App\Models\Product;
use App\Models\ShopOrderItem;
use App\Services\AuditLogger;
use App\Services\Media\MalwareScanner;
use App\Services\Media\MediaIngestor;
use App\Support\Cart;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/** Customers' designs, their pictures and what they approved. $owner always comes from owner(), never from a form. */
final class Studio
{
    public const MOST_DESIGNS = 50;

    public const MOST_FILES = 60;

    public const MOST_VERSIONS = 20;

    /** Approvals nobody ordered, for each customer. The oldest make room. */
    public const MOST_APPROVALS = 20;

    /** Days a visitor's design, an unused picture and an approval nobody ordered are kept. */
    public const KEPT = 30;

    /** Larger pictures need more memory than a page may use. The studio's page makes a photo smaller before it sends it. */
    public const MOST_PIXELS = 16_000_000;

    private const DIRECTORY = 'design-files';

    public function __construct(private readonly MalwareScanner $scanner, private readonly AuditLogger $audit) {}

    /** Whose designs these are: the signed-in reader's, else this visit's. Signing in takes the visit's designs along. */
    public static function owner(Session $session): string
    {
        $visitor = self::visitorOwner((new Cart($session))->visitor());
        $reader = $session->get('reader_hash');
        if (! is_string($reader)) {
            return $visitor;
        }
        foreach ([Design::class, DesignFile::class, OrderArtwork::class] as $model) {
            $model::query()->where('owner', $visitor)->update(['owner' => 'r'.$reader]);
        }

        return 'r'.$reader;
    }

    /** @param  string  $marker  Cart::visitor() */
    public static function visitorOwner(string $marker): string
    {
        return 'v'.hash('sha256', $marker);
    }

    /** What this customer approved; null when it is somebody else's or gone. */
    public static function approved(Session $session, ?string $uuid): ?OrderArtwork
    {
        return Str::isUuid($uuid) && Product::studioIsOpen() ? OrderArtwork::query()->where('uuid', $uuid)->where('owner', self::owner($session))->first() : null;
    }

    /** Everything of a reader who deletes their account, except what they ordered. */
    public function forget(string $reader): void
    {
        $this->remove('r'.$reader);
    }

    public function accept(UploadedFile $upload, string $owner): DesignFile
    {
        self::room();
        $path = (string) $upload->getRealPath();
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path) ?: '';
        $size = isset(config('media.accepted_mimes')[$mime]) ? @getimagesize($path) : false;
        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            throw self::refuse('Choose a JPEG, PNG or WebP picture.');
        }
        if ($size[0] * $size[1] > self::MOST_PIXELS) {
            throw self::refuse('This picture is too large. It can have '.(self::MOST_PIXELS / 1_000_000).' million dots at most.');
        }
        $scan = $this->scanner->scan($path);
        if ($scan['status'] === 'infected') {
            $this->audit->record('studio.file_rejected_malware', 'Upload by a customer', ['detail' => $scan['detail']]);
            throw self::refuse('The virus check refused this picture. It was not saved.');
        }
        if ($scan['status'] !== 'clean' && ! ($scan['status'] === 'unavailable' && config('media.allow_unscanned'))) {
            throw self::refuse('The picture could not be checked for viruses right now, so it was not saved. Try again in a few minutes.');
        }

        return self::inTurn(fn (): DesignFile => $this->keep($path, $mime, $upload->getClientOriginalName(), $owner));
    }

    /** Drawn anew: only what is seen stays, no place, camera or anything hidden behind it. */
    private function keep(string $path, string $mime, string $name, string $owner): DesignFile
    {
        $this->makeRoom($owner);
        $image = MediaIngestor::decode($path, $mime);
        [$width, $height] = [imagesx($image), imagesy($image)];
        $photo = $mime === 'image/jpeg';
        $uuid = (string) Str::uuid();
        $kept = self::DIRECTORY.'/'.$uuid.'/picture.'.($photo ? 'jpg' : 'png');
        $file = new DesignFile(['uuid' => $uuid, 'owner' => $owner, 'path' => $kept, 'width' => $width, 'height' => $height, 'rights_at' => now(),
            'name' => mb_substr(trim((string) preg_replace('/[^\pL\pN._ ()-]+/u', '', $name)), 0, 160) ?: 'Picture']);
        $disk = Storage::disk('local');
        $disk->makeDirectory(dirname($kept));
        // Straight into the file: a large picture does not fit in a page's memory twice.
        $done = $photo ? imagejpeg($image, $disk->path($kept), 95) : imagepng($image, $disk->path($kept), 6);
        if (max($width, $height) > 1200) {
            $small = $width >= $height ? imagescale($image, 1200) : imagescale($image, max(1, (int) round(1200 * $width / $height)), 1200);
            $done = $done && $small !== false;
            $image = $small ?: $image;
            imagesavealpha($image, true);
        }
        if (! $done || ! imagewebp($image, $disk->path($file->screenPath()), 88)) {
            $disk->deleteDirectory(dirname($kept));
            throw self::refuse('The picture could not be saved. Try again.');
        }
        $file->sha256 = (string) hash_file('sha256', $disk->path($kept));
        $file->save();

        return $file;
    }

    public function deleteFile(DesignFile $file): bool
    {
        if (Design::uses($file->uuid)) {
            return false;
        }
        Storage::disk('local')->deleteDirectory(dirname($file->path));
        $file->delete();

        return true;
    }

    /**
     * @param  array<mixed>  $raw
     * @return array{sides: array<string, list<array<string, mixed>>>}
     */
    public function clean(array $raw, Product $product, string $owner): array
    {
        return DesignContent::clean($raw, $product->studio ?? [], self::sizes($this->files($raw, $owner)));
    }

    /** @return list<array{side: string, id: string, problem: string}> */
    public function problems(Design $design): array
    {
        return DesignContent::problems($content = DesignContent::open($design->content, $design->product?->studio), $design->product->studio ?? [], self::sizes($this->files($content, $design->owner)));
    }

    /** @param  array{sides: array<string, list<array<string, mixed>>>}  $content */
    public function create(Product $product, string $owner, string $name, array $content): Design
    {
        if (Design::query()->where('owner', $owner)->count() >= self::MOST_DESIGNS) {
            throw self::refuse('You can keep '.self::MOST_DESIGNS.' designs. Delete one first.');
        }

        return Design::query()->create(['uuid' => (string) Str::uuid(), 'owner' => $owner, 'product_id' => $product->id, 'name' => $name, 'content' => $content, 'revision' => 1]);
    }

    /**
     * @param  array{sides: array<string, list<array<string, mixed>>>}  $content
     * @return bool false when it was saved somewhere else since
     */
    public function save(Design $design, int $revision, array $content, ?string $name = null): bool
    {
        return DB::transaction(function () use ($design, $revision, $content, $name): bool {
            $now = Design::query()->whereKey($design->id)->lockForUpdate()->first();
            if ($now === null || $now->revision !== $revision) {
                return false;
            }
            // The page saves by itself every few seconds; one step back every two minutes is enough.
            if ($now->content !== $content && ! $now->versions()->where('created_at', '>', now()->subMinutes(2))->exists()) {
                $now->versions()->create(['revision' => $now->revision, 'content' => $now->content]);
                $old = $now->versions()->skip(self::MOST_VERSIONS)->take(100)->pluck('id');
                $now->versions()->whereKey($old->all())->delete();
            }
            $now->update(['content' => $content, 'revision' => $revision + 1] + ($name === null ? [] : ['name' => $name]));
            $design->setRawAttributes($now->getAttributes(), true);

            return true;
        }, 3);
    }

    public function delete(Design $design): void
    {
        $design->versions()->delete();
        $design->delete();
    }

    /** @return OrderArtwork|null null when the design was saved somewhere else since the customer looked at it */
    public function approve(Design $design, int $revision): ?OrderArtwork
    {
        self::room();

        return self::inTurn(fn (): ?OrderArtwork => $this->seal($design, $revision));
    }

    private function seal(Design $design, int $revision): ?OrderArtwork
    {
        $uuid = (string) Str::uuid();
        $directory = OrderArtwork::DIRECTORY.'/'.$uuid;
        $disk = Storage::disk('local');
        try {
            return DB::transaction(function () use ($design, $revision, $uuid, $directory, $disk): ?OrderArtwork {
                $now = Design::query()->whereKey($design->id)->lockForUpdate()->first();
                if ($now === null || $now->revision !== $revision) {
                    return null;
                }
                $studio = $now->product->studio ?? throw self::refuse('This T-shirt can no longer be designed.');
                // Looked at again: the print sizes may have changed since it was saved.
                $content = $this->clean(DesignContent::open($now->content, $studio), $now->product, $now->owner);
                if (DesignContent::isEmpty($content)) {
                    throw self::refuse('Add a text or a picture first.');
                }
                $files = $this->files($content, $now->owner);
                if (array_intersect(DesignContent::STOPS, array_column(DesignContent::problems($content, $studio, self::sizes($files)), 'problem')) !== []) {
                    throw self::refuse('Something would not print well. Correct what is marked in red first.');
                }
                $areas = array_intersect_key($studio['areas'], $content['sides']);
                // Pressed again without a change: the same approval, not another copy of every picture.
                $same = OrderArtwork::query()->where('owner', $now->owner)->where('design_id', $now->id)->where('created_at', '>', now()->subDays(7))->latest('id')->first();
                if ($same !== null && $same->product_id === $now->product_id && $same->content == $content && $same->areas == $areas && $same->isIntact()) {
                    return $same;
                }
                $kept = [];
                foreach ($files as $file) {
                    $path = $directory.'/'.basename(dirname($file->path)).'.'.pathinfo($file->path, PATHINFO_EXTENSION);
                    $disk->makeDirectory($directory);
                    // The same file under a second name where the disk can do that: it takes no room, and outlives the first.
                    if (! @link($disk->path($file->path), $disk->path($path)) && ! $disk->copy($file->path, $path)) {
                        throw new RuntimeException('A picture of a design could not be kept.');
                    }
                    $kept[$file->uuid] = ['path' => $path, 'sha256' => $file->sha256];
                }
                $artwork = new OrderArtwork(['uuid' => $uuid, 'owner' => $now->owner, 'design_id' => $now->id, 'product_id' => $now->product_id, 'name' => $now->name,
                    'content' => $content, 'areas' => $areas, 'files' => $kept, 'sha256' => OrderArtwork::seal($content, $areas, $kept), 'approved_at' => now()]);
                foreach ($artwork->sides() as $side) {
                    if (! $disk->put($artwork->picturePath($side), self::draw($content['sides'][$side], $areas[$side], $files, 600))) {
                        throw new RuntimeException('The picture of a design could not be kept.');
                    }
                }
                $artwork->save();
                $old = $this->unordered()->where('owner', $now->owner)->latest('id')->skip(self::MOST_APPROVALS)->take(100)->get();
                DB::afterCommit(fn () => $old->each(fn (OrderArtwork $one) => $this->deleteArtwork($one)));

                return $artwork;
            });
        } catch (\Throwable $e) {
            $disk->deleteDirectory($directory);
            throw $e;
        }
    }

    /** One side as it will be printed, small enough for a page. */
    public function picture(Design $design, string $side, int $width = 900): string
    {
        $area = $design->product->studio['areas'][$side] ?? throw new RuntimeException('There is no such side.');

        return self::draw($design->content['sides'][$side] ?? [], $area, $this->files($design->content, $design->owner), $width);
    }

    /**
     * @param  list<array<string, mixed>>  $objects
     * @param  array{w: int|float, h: int|float, safe: int|float}  $area
     * @param  array<string, DesignFile>  $files
     */
    private static function draw(array $objects, array $area, array $files, int $width): string
    {
        $paths = array_map(fn (DesignFile $file) => Storage::disk('local')->path($file->screenPath()), $files);

        // A long narrow side is made smaller instead of very high.
        return DesignPrint::png($objects, $area, $paths, max(1, (int) round($width * min(1 / $area['w'], 4 / 3 / $area['h']) * 25.4)));
    }

    /** What the privacy page promises (KEPT). */
    public function prune(): void
    {
        $before = now()->subDays(self::KEPT);
        Design::query()->where('owner', 'like', 'v%')->where('updated_at', '<', $before)->lazyById(100)->each(fn (Design $design) => $this->delete($design));
        $this->unordered()->where('created_at', '<', $before)->lazyById(100)->each(fn (OrderArtwork $artwork) => $this->deleteArtwork($artwork));
        DesignFile::query()->where('created_at', '<', $before)->lazyById(100)->each(fn (DesignFile $file) => $this->deleteFile($file));
    }

    /** @return Builder<OrderArtwork> */
    private function unordered(): Builder
    {
        return OrderArtwork::query()->whereNotIn('id', ShopOrderItem::query()->whereNotNull('artwork_id')->select('artwork_id'));
    }

    /** Looked at again under a lock, which an order takes too (ShopCheckout): what somebody just ordered stays. */
    private function deleteArtwork(OrderArtwork $artwork): void
    {
        $gone = DB::transaction(function () use ($artwork): bool {
            $locked = OrderArtwork::query()->whereKey($artwork->id)->lockForUpdate()->first();
            if ($locked === null || ShopOrderItem::query()->where('artwork_id', $locked->id)->lockForUpdate()->exists()) {
                return false;
            }

            return (bool) $locked->delete();
        }, 3);
        if ($gone) {
            Storage::disk('local')->deleteDirectory(OrderArtwork::DIRECTORY.'/'.$artwork->uuid);
        }
    }

    /** The oldest pictures that no design uses go when a customer has as many as they can keep. */
    private function makeRoom(string $owner): void
    {
        $mine = DesignFile::query()->where('owner', $owner)->orderBy('id')->get();
        $over = $mine->count() - self::MOST_FILES + 1;
        foreach ($over > 0 ? $mine : [] as $file) {
            if ($over > 0 && $this->deleteFile($file)) {
                $over--;
            }
        }
        if ($over > 0) {
            throw self::refuse('You can keep '.self::MOST_FILES.' pictures, and your designs use them all. Delete a design first.');
        }
    }

    /** Customers' pictures never take the last room of the newsroom's disk. */
    private static function room(): void
    {
        $free = disk_free_space(Storage::disk('local')->path(''));
        if ($free !== false && $free < config('shop.studio_free_bytes')) {
            Log::error('The design studio takes nothing more: the disk is almost full.', ['free' => $free]);
            throw self::refuse('Nothing more can be saved right now. Try again later.');
        }
    }

    /**
     * Two large pictures at the same moment, for the whole site: more would take the memory of the pages.
     *
     * @template T
     *
     * @param  \Closure(): T  $work
     * @return T
     */
    private static function inTurn(\Closure $work): mixed
    {
        $until = microtime(true) + config('shop.studio_wait');
        while (true) {
            foreach ([0, 1] as $n) {
                $lock = Cache::lock('studio:heavy:'.$n, 60);
                if ($lock->get()) {
                    try {
                        return $work();
                    } finally {
                        $lock->release();
                    }
                }
            }
            if (microtime(true) >= $until) {
                throw new ServiceUnavailableHttpException(10, 'Many people are designing right now. Try again in a moment.');
            }
            usleep(200_000);
        }
    }

    private function remove(string $owner): void
    {
        Design::query()->where('owner', $owner)->get()->each(fn (Design $design) => $this->delete($design));
        $this->unordered()->where('owner', $owner)->get()->each(fn (OrderArtwork $artwork) => $this->deleteArtwork($artwork));
        DesignFile::query()->where('owner', $owner)->get()->each(fn (DesignFile $file) => $this->deleteFile($file));
    }

    /**
     * The customer's own pictures that this design names.
     *
     * @param  array<mixed>  $content
     * @return array<string, DesignFile>
     */
    private function files(array $content, string $owner): array
    {
        $asked = [];
        array_walk_recursive($content, function (mixed $value, int|string $key) use (&$asked): void {
            if ($key === 'file' && is_string($value) && Str::isUuid($value)) {
                $asked[$value] = true;
            }
        });

        return $asked === [] ? [] : DesignFile::query()->where('owner', $owner)->whereIn('uuid', array_keys($asked))->orderBy('id')->get()->keyBy('uuid')->all();
    }

    /**
     * @param  array<string, DesignFile>  $files
     * @return array<string, array{width: int, height: int}>
     */
    private static function sizes(array $files): array
    {
        return array_map(fn (DesignFile $file) => ['width' => $file->width, 'height' => $file->height], $files);
    }

    private static function refuse(string $message): ValidationException
    {
        return ValidationException::withMessages(['design' => $message]);
    }
}
