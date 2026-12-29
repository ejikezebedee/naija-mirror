<?php

namespace App\Http\Controllers\Public;

use App\Models\Article;
use App\Models\Category;
use App\Support\ListingPaginator;
use App\Support\TransferMirror;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Transfer Mirror (/football): its front page, and a page for each format and for all its stories. */
class FootballController
{
    /** The page with every story of the section, beside the formats' own pages. */
    public const ALL = 'latest';

    /** How many stories of one format the front page shows. */
    private const SHOWN = 4;

    public function index(): View
    {
        $section = $this->section();
        $lead = $this->newest(TransferMirror::stories())->first();
        $formats = TransferMirror::formats() ?? [];
        // The numbers first and then every story at once, so ten formats do not load their writers and pictures ten times.
        $chosen = [];
        foreach ($lead === null ? [] : [...$formats, null] as $format) {
            $chosen[(string) $format] = $this->order(TransferMirror::stories()->where('football_format', $format)->whereKeyNot($lead->id))->limit(self::SHOWN)->pluck('id')->all();
        }
        $stories = $this->newest(TransferMirror::stories()->whereKey(array_merge([], ...array_values($chosen))))->get()->keyBy('id');

        return view('football.index', [
            'category' => $section,
            'lead' => $lead,
            'formats' => $formats,
            'shelves' => array_filter(array_map(fn (array $ids) => collect($ids)->map(fn ($id) => $stories->get($id))->filter()->values(), $chosen), fn ($shelf) => $shelf->isNotEmpty()),
        ]);
    }

    public function format(Request $request, string $format): View
    {
        $section = $this->section();
        $query = TransferMirror::stories()->when($format !== self::ALL, fn (Builder $q) => $q->where('football_format', $format));

        return view('football.format', [
            'category' => $section,
            'format' => $format,
            'title' => TransferMirror::FORMATS[$format][0] ?? 'All stories',
            'description' => TransferMirror::FORMATS[$format][1] ?? 'Every story of Transfer Mirror, newest first.',
            'formats' => TransferMirror::formats() ?? [],
            'articles' => ListingPaginator::for($request, $this->newest($query), (int) config('site.per_page')),
        ]);
    }

    /** The section itself; 404 while it is switched off or not made yet. */
    private function section(): Category
    {
        abort_unless(TransferMirror::enabled(), 404);

        return Category::query()->with('parent')->where('slug', TransferMirror::SECTION)->whereNotNull('parent_id')->firstOrFail();
    }

    /**
     * @param  Builder<Article>  $query
     * @return Builder<Article>
     */
    private function newest(Builder $query): Builder
    {
        return $this->order($query)->with(['category.parent', 'author', 'leadMedia', 'audio', 'sourceRecords']);
    }

    /**
     * @param  Builder<Article>  $query
     * @return Builder<Article>
     */
    private function order(Builder $query): Builder
    {
        return $query->orderByDesc('publish_at')->orderByDesc('id');
    }
}
