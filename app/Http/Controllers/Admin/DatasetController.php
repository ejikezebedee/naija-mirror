<?php

namespace App\Http\Controllers\Admin;

use App\Models\DataChart;
use App\Models\Dataset;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use App\Services\Data\ChartRenderer;
use App\Services\Data\CsvImporter;
use App\Support\EditorTrail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Data journalism desk (plan module 23): datasets with source, licence and method; charts drawn from them.
 * Preparing needs `datasets.manage`; putting a dataset (and its charts) in front of readers needs
 * `datasets.publish`, and with independent approval on, someone who did not edit it since it was last published.
 */
class DatasetController
{
    public function __construct(private readonly AuditLogger $audit, private readonly ContentCache $cache) {}

    public function index(): View
    {
        Gate::authorize('datasets.manage');

        return view('admin.datasets.index', ['datasets' => Dataset::query()
            ->select(['id', 'title', 'slug', 'status', 'row_count', 'source_name', 'updated_at'])
            ->withCount('charts')->latest('updated_at')->get()]);
    }

    public function store(Request $request, CsvImporter $importer): RedirectResponse
    {
        Gate::authorize('datasets.manage');
        $data = $this->validateDetails($request) + $request->validate(['csv' => ['required', 'file']], ['csv.required' => 'Choose the CSV file.']);
        $table = $importer->import($request->file('csv'));

        $user = $request->user();
        $dataset = DB::transaction(function () use ($data, $table, $user) {
            $dataset = Dataset::create($this->details($data) + ['slug' => $this->uniqueSlug($data['title']), 'columns' => $table['columns'],
                'rows' => $table['rows'], 'row_count' => count($table['rows']), 'decimal_comma' => $table['decimal_comma'], 'created_by' => $user->id]);
            EditorTrail::add($dataset, $user->id);

            return $dataset;
        });
        $this->audit->record('dataset.created', $dataset, ['rows' => $dataset->row_count, 'columns' => count($dataset->columns)], $user);

        return redirect()->route('admin.datasets.edit', $dataset)->with('message', 'Dataset saved as a draft: '.number_format($dataset->row_count).' rows. Add a chart below.');
    }

    public function edit(Dataset $dataset, ChartRenderer $renderer): View
    {
        Gate::authorize('datasets.manage');

        return view('admin.datasets.edit', [
            'dataset' => $dataset->load('charts.dataset'),
            'previews' => $dataset->charts->mapWithKeys(fn (DataChart $c) => [$c->id => $renderer->render($c, false)]),
            'canPublish' => request()->user()->canAccess('datasets.publish'),
        ]);
    }

    public function update(Request $request, Dataset $dataset, CsvImporter $importer): RedirectResponse
    {
        Gate::authorize('datasets.manage');
        $data = $this->validateDetails($request) + $request->validate(['csv' => ['nullable', 'file'], 'decimal_comma' => ['nullable', 'boolean']]);
        $table = $request->hasFile('csv') ? $importer->import($request->file('csv')) : null;

        $unpublished = $this->changing($request, $dataset, function (Dataset $locked) use ($data, $table) {
            if ($table !== null) {
                $needed = $locked->charts()->get()->flatMap(fn (DataChart $c) => [$c->label_column, ...$c->value_columns])->max() ?? -1;
                if ($needed >= count($table['columns'])) {
                    throw ValidationException::withMessages(['csv' => 'The new file has fewer columns than this dataset\'s charts use. Keep the same columns, or remove those charts first.']);
                }
                $locked->fill(['columns' => $table['columns'], 'rows' => $table['rows'], 'row_count' => count($table['rows'])]);
            }
            if (array_key_exists('decimal_comma', $data) && $data['decimal_comma'] !== null) {
                $locked->decimal_comma = (bool) $data['decimal_comma'];
            }
            $locked->fill($this->details($data))->save();
        });
        $this->audit->record('dataset.updated', $dataset, ['data_replaced' => $table !== null, 'rows' => $dataset->fresh()?->row_count], $request->user());

        return back()->with('message', 'Dataset saved.'.($unpublished ? ' It is off the website until another editor publishes it again.' : ''));
    }

    public function publish(Request $request, Dataset $dataset): RedirectResponse
    {
        Gate::authorize('datasets.publish');
        $user = $request->user();
        DB::transaction(function () use ($dataset, $user) {
            $locked = Dataset::query()->lockForUpdate()->findOrFail($dataset->id);
            if ($locked->isPublished()) {
                return;
            }
            if (config('newsroom.independent_approval') && EditorTrail::isIneligibleVerifier($locked, $user->id)) {
                throw ValidationException::withMessages(['publish' => 'Someone who did not prepare or edit this dataset must publish it.']);
            }
            $locked->forceFill(['status' => 'published', 'published_at' => $locked->published_at ?? now(), 'published_by' => $user->id])->save();
            EditorTrail::resetOnVerification($locked);
        });
        $this->cache->bump();
        $this->audit->record('dataset.published', $dataset, [], $user);

        return back()->with('message', 'Published. The dataset page and its charts in stories are now public.');
    }

    public function unpublish(Request $request, Dataset $dataset): RedirectResponse
    {
        Gate::authorize('datasets.publish');
        $dataset->forceFill(['status' => 'draft'])->save();
        $this->cache->bump();
        $this->audit->record('dataset.unpublished', $dataset, [], $request->user());

        return back()->with('message', 'Taken off the website. Its charts no longer show in stories.');
    }

    public function storeChart(Request $request, Dataset $dataset): RedirectResponse
    {
        Gate::authorize('datasets.manage');
        $data = $this->validateChart($request, $dataset);
        $chart = null;
        $unpublished = $this->changing($request, $dataset, function (Dataset $locked) use ($data, $request, &$chart) {
            $chart = $locked->charts()->create($data + ['created_by' => $request->user()->id]);
        });
        $this->audit->record('dataset.chart_created', $dataset, ['chart' => $chart?->id], $request->user());

        return back()->with('message', 'Chart added. To put it in a story, add a line with only '.$chart?->embedCode().'.'.($unpublished ? ' The dataset is off the website until another editor publishes it again.' : ''));
    }

    public function updateChart(Request $request, Dataset $dataset, DataChart $chart): RedirectResponse
    {
        Gate::authorize('datasets.manage');
        abort_unless((int) $chart->dataset_id === (int) $dataset->id, 404);
        $data = $this->validateChart($request, $dataset);
        $unpublished = $this->changing($request, $dataset, fn () => $chart->fill($data)->save());
        $this->audit->record('dataset.chart_updated', $dataset, ['chart' => $chart->id], $request->user());

        return back()->with('message', 'Chart saved.'.($unpublished ? ' The dataset is off the website until another editor publishes it again.' : ''));
    }

    public function destroyChart(Request $request, Dataset $dataset, DataChart $chart): RedirectResponse
    {
        Gate::authorize('datasets.manage');
        abort_unless((int) $chart->dataset_id === (int) $dataset->id, 404);
        $this->changing($request, $dataset, fn () => $chart->delete());
        $this->audit->record('dataset.chart_deleted', $dataset, ['chart' => $chart->id], $request->user());

        return back()->with('message', 'Chart removed. Stories that embedded it no longer show it.');
    }

    /**
     * Apply a change under a row lock and record the editor. A published dataset changes in place; with independent
     * approval on, the change takes it off the website until someone else republishes it. Returns true if it did.
     */
    private function changing(Request $request, Dataset $dataset, \Closure $change): bool
    {
        $user = $request->user();
        if ($dataset->isPublished() && ! $user->canAccess('datasets.publish')) {
            abort(403, 'Only editors who can publish may change a published dataset.');
        }
        $unpublished = DB::transaction(function () use ($dataset, $change, $user) {
            $locked = Dataset::query()->lockForUpdate()->findOrFail($dataset->id);
            // Checked again under the lock: it may have been published while this request was being prepared.
            abort_if($locked->isPublished() && ! $user->canAccess('datasets.publish'), 403, 'Only editors who can publish may change a published dataset.');
            $change($locked);
            $locked->touch();
            EditorTrail::add($locked, $user->id);
            if ($locked->isPublished() && config('newsroom.independent_approval')) {
                $locked->forceFill(['status' => 'draft'])->save();

                return true;
            }

            return false;
        });
        $this->cache->bump();

        return $unpublished;
    }

    /** @return array<string, mixed> */
    private function validateDetails(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'summary' => ['nullable', 'string', 'max:3000'],
            'source_name' => ['required', 'string', 'max:200'],
            'source_url' => ['nullable', 'url:https,http', 'max:2048'],
            'licence' => ['nullable', 'string', 'max:200'],
            'methodology' => ['nullable', 'string', 'max:10000'],
        ], ['source_name.required' => 'Say where the data comes from (for example "National Bureau of Statistics").']);
    }

    /** @param array<string, mixed> $data */
    private function details(array $data): array
    {
        return array_intersect_key($data, array_flip(['title', 'summary', 'source_name', 'source_url', 'licence', 'methodology']));
    }

    /** @return array<string, mixed> */
    private function validateChart(Request $request, Dataset $dataset): array
    {
        $last = count($dataset->columns) - 1;
        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'type' => ['required', Rule::in(array_keys(DataChart::TYPES))],
            'label_column' => ['required', 'integer', 'min:0', 'max:'.$last],
            'value_columns' => ['required', 'array', 'min:1'],
            'value_columns.*' => ['integer', 'distinct', 'min:0', 'max:'.$last],
            'unit' => ['nullable', 'string', 'max:40'],
            'caption' => ['nullable', 'string', 'max:500'],
        ], ['value_columns.required' => 'Choose at least one column of values.']);
        $values = array_values(array_diff(array_map('intval', $data['value_columns']), [(int) $data['label_column']]));
        $max = DataChart::TYPES[$data['type']]['max'];
        if ($values === [] || count($values) > $max) {
            throw ValidationException::withMessages(['value_columns' => 'A '.$data['type'].' chart shows between 1 and '.$max.' value column'.($max > 1 ? 's' : '').', other than the label column.']);
        }

        return ['value_columns' => $values, 'label_column' => (int) $data['label_column']] + $data;
    }

    private function uniqueSlug(string $title): string
    {
        $base = Str::limit(Str::slug($title), 100, '') ?: 'dataset';
        $slug = $base;
        for ($i = 2; Dataset::query()->where('slug', $slug)->exists(); $i++) {
            $slug = $base.'-'.$i;
        }

        return $slug;
    }
}
