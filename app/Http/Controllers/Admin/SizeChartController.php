<?php

namespace App\Http\Controllers\Admin;

use App\Models\ProductLabel;
use App\Models\SizeChart;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use App\Services\Shop\Legal\SizeTable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Size tables the owner types once and uses for many products. */
final class SizeChartController
{
    public function __construct(private readonly AuditLogger $audit, private readonly ContentCache $cache) {}

    public function index(): View
    {
        $this->allow();

        return view('admin.shop.sizes', ['charts' => SizeChart::query()->withCount('labels')->orderBy('name')->get()]);
    }

    public function store(Request $request): RedirectResponse
    {
        return $this->save($request, new SizeChart);
    }

    public function update(Request $request, SizeChart $chart): RedirectResponse
    {
        return $this->save($request, $chart);
    }

    public function destroy(SizeChart $chart): RedirectResponse
    {
        $this->allow();
        $this->audit->record('shop.size_table_deleted', $chart, ['name' => $chart->name]);
        $chart->delete();
        $this->cache->bump();

        return redirect()->route('admin.shop.sizes')->with('message', 'The table is deleted. Products that used it show none now.');
    }

    private function save(Request $request, SizeChart $chart): RedirectResponse
    {
        $this->allow();
        $data = $request->validate(['name' => ['required', 'string', 'max:120'], 'measured' => ['required', Rule::in(array_keys(SizeChart::MEASURED))], 'table' => ['required', 'string', 'max:6000'], 'note' => ['nullable', 'string', 'max:300']], ['measured.*' => 'Choose what was measured.', 'table.required' => 'Type the table.']);
        $chart->fill(['name' => $data['name'], 'measured' => $data['measured'], 'note' => $data['note'] ?? null] + SizeTable::read($data['table']))->save();
        $this->audit->record('shop.size_table', $chart, ['name' => $chart->name]);
        $this->cache->bump();

        return redirect()->route('admin.shop.sizes')->with('message', 'Saved. Choose this table on the “Labels and safety” page of a product.');
    }

    private function allow(): void
    {
        Gate::authorize('shop.manage');
        abort_unless(ProductLabel::ready(), 404);
    }
}
