<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Public\ShopController;
use App\Models\Product;
use App\Models\ProductCollection;
use App\Models\ShopContent;
use App\Services\AuditLogger;
use App\Services\Media\MediaIngestor;
use App\Services\Shop\Contents;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Texts, banners and pages of the shop, written in the office: draft, look, publish, and back to an earlier version. */
class ShopContentController
{
    public function __construct(private readonly Contents $contents, private readonly AuditLogger $audit) {}

    public function index(): View
    {
        $this->allow();
        $rows = ShopContent::query()->whereNull('ended_at')->orWhere('spot', 'like', 'page-%')->orderBy('id')->get();
        $spots = collect(['bar', 'front'])->merge(Product::hasCatalogue() ? ProductCollection::query()->orderBy('name')->pluck('id')->map(fn (int $id) => 'collection-'.$id) : [])
            ->merge($rows->pluck('spot')->filter(fn (string $s) => str_starts_with($s, 'page-'))->unique());

        return view('admin.shop.contents', ['spots' => $spots->map(fn (string $spot) => ['spot' => $spot, 'name' => (string) Contents::name($spot),
            'live' => $rows->first(fn (ShopContent $c) => $c->spot === $spot && $c->published_at !== null && $c->ended_at === null), 'draft' => $rows->first(fn (ShopContent $c) => $c->spot === $spot && $c->published_at === null)])->values()]);
    }

    public function pages(Request $request): RedirectResponse
    {
        $this->allow();
        $data = $request->validate(['title' => ['required', 'string', 'max:120'], 'like' => ['nullable', 'string', 'max:180']]);
        $spot = $this->contents->page(trim($data['title']), $data['like'] ?? null, $request->user());
        $this->audit->record('shop.page_started', null, ['spot' => $spot]);

        return redirect()->route('admin.shop.content.edit', $spot)->with('message', 'Your page is a draft now. Buyers do not see it yet.');
    }

    public function edit(string $spot): View
    {
        $this->allow($spot);
        $draft = $this->contents->draft($spot);
        $live = $this->contents->onShow($spot);

        return view('admin.shop.content', ['spot' => $spot, 'name' => Contents::name($spot), 'draft' => $draft, 'live' => $live, 'content' => $draft->content ?? $live->content ?? [],
            'places' => $this->contents->places(), 'products' => Product::query()->when(Product::hasCatalogue(), fn ($q) => $q->whereNull('archived_at'))->orderBy('name')->get(['id', 'name', 'published']),
            'collections' => Product::hasCatalogue() ? ProductCollection::query()->orderBy('name')->pluck('name', 'id') : collect(),
            'versions' => ShopContent::query()->with('user')->where('spot', $spot)->whereNotNull('published_at')->orderByDesc('id')->limit(20)->get()]);
    }

    /** Every button of the form saves the draft first, so nothing typed is lost; no script is needed. */
    public function save(Request $request, string $spot, MediaIngestor $ingestor): RedirectResponse
    {
        $this->allow($spot);
        $places = Rule::in(array_keys($this->contents->places()));
        $data = $request->validate([
            'edits' => ['required', 'integer', 'min:0'],
            'do' => ['required', 'string', 'regex:/^(save|look|publish|add:('.implode('|', array_keys(Contents::KINDS)).')|(up|down|remove):\d{1,2})$/D'],
            ...($spot === 'bar' ? ['text' => ['nullable', 'string', 'max:160'], 'to' => ['nullable', 'string', $places], 'from' => $time = ['nullable', 'date_format:Y-m-d\TH:i'], 'until' => $time] : [
                ...(str_starts_with($spot, 'page-') ? ['title' => ['required', 'string', 'max:120'], 'summary' => ['nullable', 'string', 'max:200'], 'listed' => ['nullable', 'boolean']] : []),
                'blocks' => ['nullable', 'array', 'max:'.Contents::MOST_BLOCKS],
                'blocks.*' => ['array'],
                'blocks.*.kind' => ['required', Rule::in(array_keys(Contents::KINDS))],
                'blocks.*.heading' => ['nullable', 'string', 'max:120'],
                'blocks.*.text' => ['nullable', 'string', 'max:5000'],
                'blocks.*.label' => ['nullable', 'string', 'max:40'],
                'blocks.*.to' => ['nullable', 'string', $places],
                'blocks.*.products' => ['nullable', 'array', 'max:'.Contents::MOST_PRODUCTS],
                'blocks.*.products.*' => ['integer', Rule::exists('products', 'id')],
                'blocks.*.collection' => ['nullable', 'integer', Rule::exists('product_collections', 'id')],
                'blocks.*.media' => ['nullable', 'integer', Rule::exists('media', 'id')],
                'blocks.*.alt' => ['nullable', 'string', 'max:200'],
                'blocks.*.file' => ['nullable', 'file', 'max:'.config('media.max_upload_kb'), 'mimetypes:image/jpeg,image/png,image/webp'],
                'blocks.*.from' => ['nullable', 'date_format:Y-m-d\TH:i'],
                'blocks.*.until' => ['nullable', 'date_format:Y-m-d\TH:i'],
            ]),
        ], ['blocks.max' => 'That is more than '.Contents::MOST_BLOCKS.' blocks. Take one away first.', 'blocks.*.products.max' => 'Choose at most '.Contents::MOST_PRODUCTS.' products in one block.', 'to.in' => 'Choose a page of the shop from the list.', 'blocks.*.to.in' => 'Choose a page of the shop from the list.'],
            ['blocks.*.heading' => 'heading', 'blocks.*.text' => 'text', 'blocks.*.label' => 'words on the button', 'blocks.*.alt' => 'words about the picture', 'blocks.*.file' => 'picture']);
        [$do, $which] = explode(':', $data['do']) + ['', ''];
        $note = '';

        if ($spot === 'bar') {
            $this->inOrder($data, 'until');
            $content = array_filter(array_intersect_key($data, array_flip(['text', 'to', 'from', 'until'])), fn (?string $v) => $v !== null);
        } else {
            $blocks = [];
            foreach (array_values($data['blocks'] ?? []) as $i => $block) {
                $this->inOrder($block, "blocks.$i.until");
                if (($block['file'] ?? null) instanceof UploadedFile && $block['kind'] === 'picture') {
                    $media = ProductController::picture($block['file'], ($block['alt'] ?? '') ?: 'Picture in the shop', $request->user(), $ingestor);
                    $block['media'] = $media->id;
                    $note = $media->isPublic() ? $note : ' A new picture appears after it is approved in the media library.';
                }
                $blocks[] = Contents::clean($block);
            }
            $blocks = $this->arrange($blocks, $do, $which);
            $content = (str_starts_with($spot, 'page-') ? array_filter(['title' => trim($data['title']), 'summary' => $data['summary'] ?? null, 'listed' => $request->boolean('listed')], fn (mixed $v) => $v !== null) : []) + ['blocks' => $blocks];
        }
        $this->contents->save($spot, $content, (int) $data['edits'], $request->user());
        if ($do === 'publish') {
            return $this->publish($request, $spot);
        }
        $to = $do === 'look' ? redirect()->route('admin.shop.content.preview', $spot) : redirect()->to(route('admin.shop.content.edit', $spot).($do === 'add' ? '#block-'.count($content['blocks'] ?? []) : ''));

        return $to->with('message', 'Saved as a draft. Buyers do not see it before you publish it.'.$note);
    }

    /** The page as buyers would see it with the draft. */
    public function preview(Request $request, string $spot, ShopController $shop): Response
    {
        $this->allow($spot);
        $content = $this->contents->draft($spot)->content ?? $this->contents->onShow($spot)->content ?? [];
        $request->attributes->set(Contents::TRYING, [$spot => $content]);
        $view = match (true) {
            str_starts_with($spot, 'collection-') => $shop->collectionPage(ProductCollection::query()->findOrFail((int) substr($spot, 11))),
            str_starts_with($spot, 'page-') => $shop->contentPage(substr($spot, 5), $content),
            default => $shop->index($request),
        };

        return response($view)->header('X-Robots-Tag', 'noindex, nofollow')->header('Cache-Control', 'private, no-store');
    }

    public function publish(Request $request, string $spot): RedirectResponse
    {
        $this->allow($spot);
        try {
            $this->contents->publish($spot, $request->user());
        } catch (ValidationException $e) {
            throw $e->redirectTo(route('admin.shop.content.edit', $spot));
        }
        $this->audit->record('shop.content_published', null, ['spot' => $spot]);

        return redirect()->route('admin.shop.content.edit', $spot)->with('message', 'Published. Buyers see it now.');
    }

    public function again(Request $request, string $spot, ShopContent $version): RedirectResponse
    {
        $this->allow($spot);
        abort_unless($version->spot === $spot && $version->published_at !== null, 404);
        $this->contents->again($version, $request->user());
        $this->audit->record('shop.content_restored', null, ['spot' => $spot, 'version' => $version->id]);

        return redirect()->route('admin.shop.content.edit', $spot)->with('message', 'Buyers see that earlier version again.');
    }

    public function down(string $spot): RedirectResponse
    {
        $this->allow($spot);
        $this->contents->down($spot);
        $this->audit->record('shop.content_taken_down', null, ['spot' => $spot]);

        return redirect()->route('admin.shop.content.edit', $spot)->with('message', 'Taken away. Buyers do not see it any more. You find it below under “Earlier versions”.');
    }

    public function drop(string $spot): RedirectResponse
    {
        $this->allow($spot);
        $this->contents->dropDraft($spot);
        $this->audit->record('shop.content_draft_dropped', null, ['spot' => $spot]);

        return redirect()->route('admin.shop.content')->with('message', 'The draft is gone. What buyers see did not change.');
    }

    private function allow(?string $spot = null): void
    {
        abort_unless(Gate::any(['shop.manage', 'shop.marketing']), 403);
        abort_unless(Contents::isOpen() && ($spot === null || Contents::name($spot) !== null), 404);
    }

    /** @param  array<string, mixed>  $part */
    private function inOrder(array $part, string $field): void
    {
        if (isset($part['from'], $part['until']) && $part['until'] <= $part['from']) {
            throw ValidationException::withMessages([$field => 'It must end after it starts.']);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $blocks
     * @return list<array<string, mixed>>
     */
    private function arrange(array $blocks, string $do, string $which): array
    {
        $at = (int) $which;
        if ($do === 'add') {
            if (count($blocks) >= Contents::MOST_BLOCKS) {
                throw ValidationException::withMessages(['blocks' => 'That is more than '.Contents::MOST_BLOCKS.' blocks. Take one away first.']);
            }
            $blocks[] = ['kind' => $which];
        } elseif ($do === 'remove') {
            unset($blocks[$at]);
        } elseif ($do === 'up' || $do === 'down') {
            $other = $do === 'up' ? $at - 1 : $at + 1;
            if (isset($blocks[$at], $blocks[$other])) {
                [$blocks[$at], $blocks[$other]] = [$blocks[$other], $blocks[$at]];
            }
        }

        return array_values($blocks);
    }
}
