<?php

namespace App\Http\Controllers\Public;

use App\Models\Design;
use App\Models\DesignFile;
use App\Models\DesignVersion;
use App\Models\Product;
use App\Services\Studio\DesignContent;
use App\Services\Studio\DesignPrint;
use App\Services\Studio\Studio;
use App\Services\Studio\StudioFonts;
use App\Support\Money;
use App\Support\Shop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** The design studio of a T-shirt. Somebody else's design or picture is "not found", whoever asks. */
final class StudioController
{
    public function __construct(private readonly Studio $studio) {}

    public function show(string $slug): View
    {
        $product = $this->product($slug);
        $studio = $product->studio;

        return view('shop.design', ['product' => $product, 'buyable' => $product->withDesign(1)->state() === Product::ON_SITE, 'config' => [
            'product' => $product->slug, 'areas' => $studio['areas'], 'sides' => array_intersect_key(DesignContent::SIDES, $studio['areas']), 'shirt' => $studio['shirt'] ?? '#ffffff', 'fonts' => StudioFonts::ALL,
            'baseline' => DesignPrint::BASELINE, 'most' => DesignContent::MOST, 'letters' => DesignContent::MOST_LETTERS, 'stops' => DesignContent::STOPS, 'maxBytes' => (int) config('media.max_upload_kb') * 1024, 'maxDots' => Studio::MOST_PIXELS,
            'prices' => array_intersect_key($product->prices(), $studio['extra'] ?? []), 'extra' => $studio['extra'] ?? [], 'signs' => array_intersect_key(Money::CURRENCIES, Money::WORLD), 'base' => url('/studio'),
        ]]);
    }

    public function upload(Request $request): JsonResponse
    {
        abort_unless(Shop::enabled() && Product::studioIsOpen(), 404);
        $request->validate(['file' => ['required', 'file', 'max:'.(int) config('media.max_upload_kb')], 'rights' => ['accepted']],
            ['rights.accepted' => 'Say that you may use this picture.', 'file.max' => 'This picture is too large: '.intdiv((int) config('media.max_upload_kb'), 1024).' MB at most.']);
        /** @var \Illuminate\Http\UploadedFile $upload */
        $upload = $request->file('file');
        $file = $this->studio->accept($upload, Studio::owner($request->session()));

        return response()->json(['id' => $file->uuid, 'name' => $file->name, 'width' => $file->width, 'height' => $file->height], 201);
    }

    public function file(Request $request, string $file): BinaryFileResponse
    {
        return response()->file(Storage::disk('local')->path($this->ownFile($request, $file)->screenPath()), ['Content-Type' => 'image/webp']);
    }

    public function deleteFile(Request $request, string $file): Response|JsonResponse
    {
        return $this->studio->deleteFile($this->ownFile($request, $file)) ? response()->noContent()
            : response()->json(['message' => 'This picture is used in one of your designs.'], 409);
    }

    public function index(Request $request): JsonResponse
    {
        abort_unless(Shop::enabled() && Product::studioIsOpen(), 404);
        $designs = Design::query()->with('product')->where('owner', Studio::owner($request->session()))->orderByDesc('updated_at')->get();

        return response()->json(['designs' => $designs->map(fn (Design $d) => ['id' => $d->uuid, 'name' => $d->name, 'product' => $d->product?->slug, 'saved' => $d->updated_at->toIso8601String()])->all()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['product' => ['required', 'string', 'max:180'], 'name' => ['nullable', 'string', 'max:80'], 'content' => ['required', 'array']]);
        $product = $this->product($data['product']);
        $owner = Studio::owner($request->session());
        $design = $this->studio->create($product, $owner, trim((string) ($data['name'] ?? '')) ?: 'My design', $this->studio->clean($data['content'], $product, $owner));

        return $this->answer($design, 201);
    }

    public function open(Request $request, string $design): JsonResponse
    {
        return $this->answer($this->own($request, $design));
    }

    public function update(Request $request, string $design): JsonResponse
    {
        $design = $this->own($request, $design);
        $data = $request->validate(['revision' => ['required', 'integer'], 'name' => ['nullable', 'string', 'max:80'], 'content' => ['required', 'array']]);
        $saved = $this->studio->save($design, (int) $data['revision'], $this->studio->clean($data['content'], $design->product, $design->owner), trim((string) ($data['name'] ?? '')) ?: null);

        return $saved ? $this->answer($design) : $this->stale();
    }

    public function version(Request $request, string $design, int $revision): JsonResponse
    {
        $design = $this->own($request, $design);
        $version = $design->versions()->where('revision', $revision)->firstOrFail();

        return response()->json(['revision' => $version->revision, 'content' => DesignContent::open($version->content, $design->product?->studio)]);
    }

    public function destroy(Request $request, string $design): Response
    {
        $this->studio->delete(Design::query()->where('owner', Studio::owner($request->session()))->where('uuid', $design)->firstOrFail());

        return response()->noContent();
    }

    public function picture(Request $request, string $design, string $side): Response
    {
        $design = $this->own($request, $design);
        abort_unless(isset($design->product->studio['areas'][$side]), 404);

        return response($this->studio->picture($design, $side), 200, ['Content-Type' => 'image/png']);
    }

    public function approve(Request $request, string $design): JsonResponse
    {
        $design = $this->own($request, $design);
        $data = $request->validate(['revision' => ['required', 'integer'], 'rights' => ['accepted']], ['rights.accepted' => 'Say that you may use everything in this design.']);
        $artwork = $this->studio->approve($design, (int) $data['revision']);

        return $artwork === null ? $this->stale() : response()->json(['artwork' => $artwork->uuid, 'sides' => $artwork->sides()], 201);
    }

    public function approved(Request $request, string $artwork, string $side): BinaryFileResponse
    {
        $artwork = Studio::approved($request->session(), $artwork);
        abort_unless($artwork !== null && in_array($side, $artwork->sides(), true) && Storage::disk('local')->exists($artwork->picturePath($side)), 404);

        return response()->file(Storage::disk('local')->path($artwork->picturePath($side)), ['Content-Type' => 'image/png', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function stale(): JsonResponse
    {
        return response()->json(['message' => 'This design was changed in another window. Reload the page to see it.'], 409);
    }

    private function answer(Design $design, int $status = 200): JsonResponse
    {
        return response()->json(['id' => $design->uuid, 'name' => $design->name, 'revision' => $design->revision, 'content' => DesignContent::open($design->content, $design->product?->studio), 'closed' => $this->closed($design), 'problems' => $this->studio->problems($design),
            'versions' => $design->versions()->get(['id', 'design_id', 'revision', 'created_at'])->map(fn (DesignVersion $v) => ['revision' => $v->revision, 'saved' => $v->created_at->toIso8601String()])->all()], $status);
    }

    /** @return list<string> sides with something on them that can no longer be printed */
    private function closed(Design $design): array
    {
        $gone = array_diff_key(array_filter($design->content['sides']), $design->product->studio['areas'] ?? []);

        return array_map(fn (string $side) => DesignContent::SIDES[$side] ?? $side, array_keys($gone));
    }

    private function product(string $slug): Product
    {
        abort_unless(Shop::enabled(), 404);
        $product = Product::query()->onSale()->with('media')->where('slug', $slug)->firstOrFail();
        abort_unless($product->hasStudio(), 404);

        return $product;
    }

    /** @return Design with a product that still has a studio */
    private function own(Request $request, string $uuid): Design
    {
        abort_unless(Shop::enabled() && Product::studioIsOpen(), 404);
        $design = Design::query()->with('product')->where('owner', Studio::owner($request->session()))->where('uuid', $uuid)->firstOrFail();
        abort_unless($design->product?->hasStudio() === true, 404);

        return $design;
    }

    private function ownFile(Request $request, string $uuid): DesignFile
    {
        abort_unless(Shop::enabled() && Product::studioIsOpen(), 404);

        return DesignFile::query()->where('owner', Studio::owner($request->session()))->where('uuid', $uuid)->firstOrFail();
    }
}
