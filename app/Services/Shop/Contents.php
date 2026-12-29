<?php

namespace App\Services\Shop;

use App\Models\Media;
use App\Models\Product;
use App\Models\ProductCollection;
use App\Models\ShopContent;
use App\Models\User;
use App\Services\ContentCache;
use App\Support\ShopSwitch;
use App\Support\Tables;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * What the office writes in the shop without a developer: the bar at the top ("bar"), blocks on the front ("front") and on the page
 * of a collection ("collection-7"), and pages of their own ("page-summer"). Each place has one draft and at most one version on show;
 * every version that was on show is kept and can be used again. Links lead only to the shop's own pages, and never to one that is hidden.
 */
final class Contents
{
    /** Kind of block => its name in the office. */
    public const KINDS = ['text' => 'Text', 'picture' => 'Picture', 'banner' => 'Banner with a button', 'products' => 'Products you choose', 'collection' => 'Products of a collection', 'question' => 'Question and answer'];

    /** What each kind keeps; anything else a form sends is dropped. */
    private const FIELDS = ['text' => ['heading', 'text'], 'picture' => ['media', 'alt', 'text'], 'banner' => ['heading', 'text', 'to', 'label'], 'products' => ['heading', 'products'], 'collection' => ['heading', 'collection'], 'question' => ['heading', 'text']];

    public const MOST_BLOCKS = 20;

    public const MOST_PRODUCTS = 8;

    /** Request attribute: a draft shown to the office in place of what is on show (spot => content). */
    public const TRYING = 'shop.trying';

    public function __construct(private readonly ContentCache $cache) {}

    public static function ready(): bool
    {
        return Tables::ready('shop_contents');
    }

    public static function isOpen(): bool
    {
        return self::ready() && ShopSwitch::Content->isOn();
    }

    /** What a place is called in the office; null when there is no such place. */
    public static function name(string $spot): ?string
    {
        return match (true) {
            $spot === 'bar' => 'Bar at the top of the shop',
            $spot === 'front' => 'Front of the shop',
            preg_match('/^collection-(\d{1,18})$/D', $spot, $m) === 1 => Product::hasCatalogue() && ($name = ProductCollection::query()->whereKey((int) $m[1])->value('name')) !== null ? 'Collection: '.$name : null,
            str_starts_with($spot, 'page-') => ($page = ShopContent::query()->where('spot', $spot)->orderByDesc('id')->first()) !== null ? 'Page: '.($page->content['title'] ?? '') : null,
            default => null,
        };
    }

    public function draft(string $spot): ?ShopContent
    {
        return ShopContent::query()->where('spot', $spot)->whereNull('published_at')->orderByDesc('id')->first();
    }

    public function onShow(string $spot): ?ShopContent
    {
        return ShopContent::query()->where('spot', $spot)->whereNotNull('published_at')->whereNull('ended_at')->orderByDesc('id')->first();
    }

    /** @return array<string, mixed> what buyers see there now; empty when nothing is on show */
    public function live(string $spot): array
    {
        if (! self::isOpen()) {
            return [];
        }
        $trying = request()->attributes->get(self::TRYING, []);

        return $trying[$spot] ?? $this->cache->remember('shop-content:'.$spot, fn () => $this->onShow($spot)->content ?? [], 60, 300);
    }

    /** @return array{text: string, url: string|null}|null */
    public function bar(): ?array
    {
        $bar = $this->live('bar');

        return ! filled($bar['text'] ?? null) || ! self::isNow($bar) ? null : ['text' => (string) $bar['text'], 'url' => $this->url($bar['to'] ?? null)];
    }

    /** @return Collection<int, array<string, mixed>> the blocks of a place, ready to show: only what has something to show today */
    public function blocks(string $spot): Collection
    {
        $blocks = array_values(array_filter($this->live($spot)['blocks'] ?? [], self::isNow(...)));
        $products = array_intersect(array_column($blocks, 'kind'), ['products', 'collection']) === [] ? collect() : Product::query()->onSale()->with('media')->get();
        $media = Media::query()->whereKey(array_column($blocks, 'media'))->get()->keyBy('id');
        $ready = [];
        foreach ($blocks as $b) {
            if ($b['kind'] === 'products' || $b['kind'] === 'collection') {
                $b['found'] = $b['kind'] === 'products' ? collect($b['products'] ?? [])->map(fn (int $id) => $products->firstWhere('id', $id))->filter()->values()
                    : $products->where('collection_id', $b['collection'] ?? 0)->take(self::MOST_PRODUCTS)->values();
                if ($b['found']->isEmpty()) {
                    continue;
                }
            } elseif ($b['kind'] === 'picture') {
                $b['picture'] = Media::forSaleOnly($media->get($b['media'] ?? 0));
                if ($b['picture']?->isPublic() !== true) {
                    continue;
                }
            } elseif ($b['kind'] === 'banner') {
                $b['url'] = $this->url($b['to'] ?? null);
            }
            $ready[] = $b;
        }

        return collect($ready);
    }

    /** @return Collection<int, array{title: string, url: string}> pages the owner wants a link to in the shop */
    public function listed(): Collection
    {
        return collect($this->pages())->filter(fn (array $page) => $page['listed'])->map(fn (array $page) => ['title' => $page['title'], 'url' => route('shop.page', $page['slug'])])->values();
    }

    /** @return list<array{slug: string, title: string, listed: bool, at: string}> every page on show */
    public function pages(): array
    {
        return ! self::isOpen() ? [] : $this->cache->remember('shop-content-pages', fn () => ShopContent::query()->where('spot', 'like', 'page-%')->whereNotNull('published_at')->whereNull('ended_at')->orderBy('id')->get()
            ->map(fn (ShopContent $c) => ['slug' => substr($c->spot, 5), 'title' => (string) ($c->content['title'] ?? ''), 'listed' => (bool) ($c->content['listed'] ?? false), 'at' => (string) $c->published_at?->toAtomString()])->values()->all(), 60, 300);
    }

    /** @return array<string, string> where a button can lead: only to the shop's own pages */
    public function places(): array
    {
        $pages = ShopContent::query()->where('spot', 'like', 'page-%')->whereNull('ended_at')->orderBy('id')->get()->mapWithKeys(fn (ShopContent $c) => ['page:'.substr($c->spot, 5) => 'Page: '.($c->content['title'] ?? '')])->all();

        return ['shop' => 'The front of the shop', 'help' => 'Help page of the shop'] + $pages + \App\Http\Controllers\Admin\ShopFrontController::places();
    }

    /** The address of a place, or null when buyers cannot open it now. */
    private function url(?string $place): ?string
    {
        [$kind, $which] = explode(':', (string) $place, 2) + ['', ''];

        return match ($kind) {
            'shop' => route('shop'),
            'help' => ShopSwitch::Help->isOn() ? route('shop.help') : null,
            'product' => Product::query()->onSale()->find((int) $which)?->url(),
            'collection' => Product::hasCatalogue() && Product::query()->onSale()->where('collection_id', (int) $which)->exists() ? ProductCollection::query()->find((int) $which)?->url() : null,
            'page' => in_array($which, array_column($this->pages(), 'slug'), true) ? route('shop.page', $which) : null,
            default => null,
        };
    }

    /** @param  array<string, mixed>  $part */
    private static function isNow(array $part): bool
    {
        return ! (isset($part['from']) && Carbon::parse($part['from'], 'UTC')->isFuture()) && ! (isset($part['until']) && Carbon::parse($part['until'], 'UTC')->isPast());
    }

    /**
     * Only what a block of its kind keeps, and only what was filled in.
     *
     * @param  array<string, mixed>  $block
     * @return array<string, mixed>
     */
    public static function clean(array $block): array
    {
        $kept = array_filter(array_intersect_key($block, array_flip([...self::FIELDS[$block['kind']], 'from', 'until'])), fn (mixed $v) => $v !== null && $v !== '' && $v !== []);
        foreach (['media', 'collection'] as $id) {
            if (isset($kept[$id])) {
                $kept[$id] = (int) $kept[$id];
            }
        }
        if (isset($kept['products'])) {
            $kept['products'] = array_values(array_unique(array_map('intval', $kept['products'])));
        }
        if (isset($kept['text'])) {
            $kept['text'] = trim(str_replace("\r\n", "\n", $kept['text']));
        }

        return ['kind' => $block['kind']] + $kept;
    }

    /** A new page, as a draft. @return string its place */
    public function page(string $title, ?string $like, User $user): string
    {
        $slug = $base = Str::limit(Str::slug($title) ?: 'page', 120, '');
        if ($slug === 'quick') {
            $slug = $base = 'quick-page'; // /shop/{product}/quick is the small window about a product
        }

        return $this->alone('pages', function () use ($title, $like, $user, $slug, $base): string {
            for ($n = 2; ShopContent::query()->where('spot', 'page-'.$slug)->exists(); $n++) {
                $slug = $base.'-'.$n;
            }
            $from = $like === null ? null : $this->draft($like) ?? $this->onShow($like);
            ShopContent::query()->create(['spot' => 'page-'.$slug, 'content' => ['title' => $title, 'blocks' => $from->content['blocks'] ?? []], 'edits' => 1, 'user_id' => $user->id]);

            return 'page-'.$slug;
        });
    }

    /**
     * @param  array<string, mixed>  $content
     * @param  int  $edits  the state of the draft the form was opened with
     */
    public function save(string $spot, array $content, int $edits, User $user): void
    {
        $this->alone($spot, function () use ($spot, $content, $edits, $user): void {
            $draft = $this->draft($spot);
            if (($draft->edits ?? 0) !== $edits) {
                throw ValidationException::withMessages(['content' => 'Somebody saved this in another window meanwhile. Nothing of yours was saved. Open this page again and make your change there.']);
            }
            ($draft ?? new ShopContent(['spot' => $spot]))->fill(['content' => $content, 'edits' => $edits + 1, 'user_id' => $user->id])->save();
        });
    }

    /** Puts the draft on show. What was there before is kept. */
    public function publish(string $spot, User $user): void
    {
        $this->alone($spot, function () use ($spot, $user): void {
            $draft = $this->draft($spot);
            $problems = $draft === null ? ['There is no draft to publish.'] : $this->problems($spot, $draft->content);
            if ($problems !== []) {
                throw ValidationException::withMessages(['content' => $problems]);
            }
            $this->end($spot);
            $draft->update(['published_at' => now(), 'user_id' => $user->id]);
        });
    }

    /** An earlier version is shown again, as a new version. The draft stays. */
    public function again(ShopContent $old, User $user): void
    {
        $this->alone($old->spot, function () use ($old, $user): void {
            $this->end($old->spot);
            ShopContent::query()->create(['spot' => $old->spot, 'content' => $old->content, 'published_at' => now(), 'user_id' => $user->id]);
        });
    }

    /** Buyers see nothing of it any more. It stays in the list of versions. */
    public function down(string $spot): void
    {
        $this->alone($spot, fn () => $this->end($spot));
    }

    public function dropDraft(string $spot): void
    {
        // A page that was never published lives only in its draft.
        $this->alone($spot, fn () => ShopContent::query()->where('spot', $spot)->whereNull('published_at')->delete());
    }

    private function end(string $spot): void
    {
        ShopContent::query()->where('spot', $spot)->whereNotNull('published_at')->whereNull('ended_at')->update(['ended_at' => now()]);
    }

    /**
     * One change of a place at a time.
     *
     * @template T
     *
     * @param  \Closure(): T  $do
     * @return T
     */
    private function alone(string $spot, \Closure $do): mixed
    {
        $done = Cache::lock('shop-content:'.$spot, 20)->block(10, fn () => DB::transaction($do));
        $this->cache->bump();

        return $done;
    }

    private static function pictureProblem(?Media $picture): ?string
    {
        return $picture?->isPublic() !== true ? 'has a picture that still waits for approval in the media library' : ($picture->isNewsOnly() ? 'has a photo that may be used for news only' : null);
    }

    /**
     * @param  array<string, mixed>  $content
     * @return list<string> why it cannot be published yet
     */
    private function problems(string $spot, array $content): array
    {
        if ($spot === 'bar') {
            return filled($content['text'] ?? null) ? [] : ['Write the text of the bar first.'];
        }
        $blocks = $content['blocks'] ?? [];
        if ($blocks === []) {
            return ['There is nothing in it yet. Add a block first.'];
        }
        $problems = [];
        foreach ($blocks as $i => $b) {
            $why = match ($b['kind']) {
                'text' => isset($b['heading']) || isset($b['text']) ? null : 'has no text',
                'picture' => ! isset($b['media']) ? 'has no picture' : (! isset($b['alt']) ? 'does not say what the picture shows' : self::pictureProblem(Media::query()->find($b['media']))),
                'banner' => isset($b['heading']) ? null : 'has no title',
                'products' => isset($b['products']) ? null : 'has no products',
                'collection' => isset($b['collection']) ? null : 'has no collection',
                default => isset($b['heading'], $b['text']) ? null : 'needs a question and an answer',
            };
            if ($why !== null) {
                $problems[] = 'Block '.($i + 1).' ('.self::KINDS[$b['kind']].') '.$why.'.';
            }
        }

        return $problems;
    }
}
