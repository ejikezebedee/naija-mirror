<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ProductType;
use App\Models\Product;
use App\Models\ProductChange;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use App\Services\Studio\DesignContent;
use App\Services\Studio\DesignPrint;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/** What the owner's printer can print on a T-shirt. The site suggests no size: only the printer knows them. */
final class StudioSettingsController
{
    public function edit(Product $product): View
    {
        $this->allow($product);

        return view('admin.shop.studio', ['product' => $product, 'studio' => $product->studio ?? []]);
    }

    public function update(Request $request, Product $product, AuditLogger $audit, ContentCache $cache): RedirectResponse
    {
        $this->allow($product);
        abort_if($product->archived_at !== null, 409);
        $request->merge(['extra' => Money::typedAll((array) $request->input('extra', []))]);
        $areas = [];
        foreach ((array) $request->input('areas', []) as $side => $area) {
            if (! is_array($area) || array_filter($area, fn (mixed $v) => $v !== null && $v !== '') !== []) {
                $areas[$side] = $area;
            }
        }
        $request->merge(['areas' => $areas]);
        $fits = function (string $name, mixed $value, \Closure $fail) use ($areas): void {
            $area = $areas[explode('.', $name)[1]] ?? [];
            if ((float) ($area['w'] ?? 0) * (float) ($area['h'] ?? 0) > DesignPrint::MOST_AREA) {
                $fail('This print is too large for the studio. The largest is about 430 × 530 mm.');
            }
        };
        $needed = $areas === [] ? 'nullable' : 'required';
        $data = $request->validate([
            'areas' => ['array:'.implode(',', array_keys(DesignContent::SIDES))],
            'areas.*' => ['array:w,h,safe'],
            'areas.*.w' => ['required', 'numeric', 'min:10', 'max:1000'],
            'areas.*.h' => ['required', 'numeric', 'min:10', 'max:1000', $fits],
            'areas.*.safe' => ['required', 'numeric', 'min:0', function (string $name, mixed $value, \Closure $fail) use ($areas): void {
                $area = $areas[explode('.', $name)[1]] ?? [];
                if (2 * (float) $value >= min((float) ($area['w'] ?? 0), (float) ($area['h'] ?? 0))) {
                    $fail('The safe edge is too wide: nothing would be left inside it.');
                }
            }],
            'min_dpi' => [$needed, 'numeric', 'min:30', 'max:1200'],
            'min_text' => [$needed, 'numeric', 'min:0.5', 'max:100'],
            'min_line' => [$needed, 'numeric', 'min:0.01', 'max:20'],
            'shirt' => [$needed, 'regex:/^#[0-9a-fA-F]{6}$/D'],
            'extra' => ['array:'.implode(',', array_keys(Money::WORLD))],
            'extra.*' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:100000000'],
        ], ['extra.*.numeric' => 'Write the price like 4.99.', 'extra.*.decimal' => 'Write the price like 4.99.', 'extra.*.min' => 'A price cannot be below 0.',
            'areas.*.*.required' => 'Fill in all three numbers of a side, or none.', 'min_dpi.required' => 'Ask your printer for this number.', 'min_text.required' => 'Ask your printer for this number.', 'min_line.required' => 'Ask your printer for this number.'],
            ['min_dpi' => 'number', 'min_text' => 'number', 'min_line' => 'number', 'areas.*.w' => 'width', 'areas.*.h' => 'height', 'areas.*.safe' => 'safe edge', 'shirt' => 'colour']);

        $studio = $areas === [] ? null : [
            // In the order of SIDES, whatever order the form had.
            'areas' => array_map(fn (array $a) => ['w' => $a['w'] + 0, 'h' => $a['h'] + 0, 'safe' => $a['safe'] + 0], array_intersect_key(array_replace(array_intersect_key(DesignContent::SIDES, $data['areas']), $data['areas']), $data['areas'])),
            'min_dpi' => $data['min_dpi'] + 0, 'min_text' => $data['min_text'] + 0, 'min_line' => $data['min_line'] + 0, 'shirt' => strtolower($data['shirt']),
            'extra' => array_map(Money::minor(...), array_filter($data['extra'] ?? [], fn (mixed $v) => $v !== null)),
        ];
        DB::transaction(function () use ($product, $studio, $request, $audit): void {
            $before = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $after = (clone $before)->fill(['studio' => $studio]);
            $after->save();
            ProductChange::remember($before, $after, $request->user());
            $audit->record('shop.studio_changed', $product, ['name' => $product->name, 'open' => $studio !== null]);
        });
        $cache->bump();

        return redirect()->route('admin.shop.studio', $product)->with('message', $studio === null ? 'Saved. Customers cannot design this T-shirt.' : 'Saved. Customers can design this T-shirt when it is shown in the shop.');
    }

    private function allow(Product $product): void
    {
        Gate::authorize('shop.manage');
        abort_unless(\App\Support\Tables::ready('designs') && $product->type === ProductType::Clothing, 404);
    }
}
