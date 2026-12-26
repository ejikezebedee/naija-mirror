<?php

namespace App\Http\Controllers\Admin;

use App\Models\Setting;
use App\Services\AuditLogger;
use App\Services\Shop\SearchWords;
use App\Support\Tables;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** What people look for in the shop, and the owner's other words for the same thing. */
final class ShopSearchController
{
    private const MOST = 200;

    public function show(): View
    {
        Gate::authorize('shop.marketing');
        abort_unless(Tables::ready('shop_searches'), 404);
        $asked = SearchWords::sums(30);

        return view('admin.shop.search', ['often' => $asked->where('found', '>', 0)->take(30), 'nothing' => $asked->where('found', 0)->take(30), 'words' => SearchWords::own(), 'first' => SearchWords::first()]);
    }

    /** The searches offered under the empty search field: only what a colleague wrote here. */
    public function first(Request $request, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('shop.marketing');
        $lines = preg_split('/\R/u', (string) ($request->validate(['first' => ['nullable', 'string', 'max:2000']])['first'] ?? '')) ?: [];
        $first = array_values(collect($lines)->map(fn (string $line) => Str::squish($line))->filter(fn (string $line) => SearchWords::plain($line) !== '')->unique(fn (string $line) => SearchWords::plain($line))->all());
        if (count($first) > SearchWords::MOST_FIRST || collect($first)->contains(fn (string $line) => mb_strlen($line) > 60)) {
            throw ValidationException::withMessages(['first' => 'At most '.SearchWords::MOST_FIRST.' lines, each with at most 60 letters.']);
        }
        Setting::put(SearchWords::FIRST, $first, $request->user()->id);
        $audit->record('shop.search_first_changed', null, ['lines' => count($first)]);

        return redirect()->route('admin.shop.search')->with('message', 'Saved. Buyers see these words when they open the search of the shop.');
    }

    public function update(Request $request, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('shop.marketing');
        $lines = preg_split('/\R/u', (string) ($request->validate(['words' => ['nullable', 'string', 'max:20000']])['words'] ?? '')) ?: [];
        $own = [];
        foreach ($lines as $line) {
            if (($line = Str::squish($line)) === '') {
                continue;
            }
            [$word, $means] = array_map(trim(...), explode('=', $line, 2)) + [1 => ''];
            if (SearchWords::plain($word) === '' || SearchWords::plain($means) === '' || str_contains($word, ' ') || mb_strlen($line) > 120) {
                throw ValidationException::withMessages(['words' => 'Write one word, then =, then what it means in your shop. This line does not fit: '.Str::limit($line, 80)]);
            }
            $own[SearchWords::plain($word)] = ['word' => $word, 'means' => $means];
        }
        if (count($own) > self::MOST) {
            throw ValidationException::withMessages(['words' => 'At most '.self::MOST.' lines.']);
        }
        Setting::put(SearchWords::KEY, array_values($own), $request->user()->id);
        $audit->record('shop.search_words_changed', null, ['lines' => count($own)]);

        return redirect()->route('admin.shop.search')->with('message', 'Saved. The search of the shop knows your words now.');
    }
}
