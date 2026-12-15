<?php

namespace App\Http\Controllers\Admin;

use App\Models\Category;
use App\Models\Tag;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Sections (categories) and tags. Nothing is deleted: URLs that readers and search engines
 * know must keep working. Slugs are fixed once a section has published work.
 */
class TaxonomyController
{
    /** Paths used by other routes under /politics and /sections. */
    private const RESERVED_SLUGS = ['data', 'politics', 'admin', 'feed', 'search'];

    public function __construct(private readonly AuditLogger $audit, private readonly ContentCache $cache) {}

    public function index(): View
    {
        Gate::authorize('taxonomy.manage');

        return view('admin.taxonomy', [
            'categories' => Category::query()->with('parent')->withCount('articles')->orderBy('position')->get(),
            'tags' => Tag::query()->withCount('articles')->orderBy('name')->get(),
        ]);
    }

    public function storeCategory(Request $request): RedirectResponse
    {
        Gate::authorize('taxonomy.manage');
        $data = $this->validateCategory($request);
        $data['slug'] = Str::slug($data['slug'] ?: $data['name']);
        $this->assertSlugAvailable($data['slug']);

        $category = Category::create($data);
        $this->audit->record('taxonomy.category_created', $category);
        $this->cache->bump();

        return back()->with('message', 'Section created.');
    }

    public function updateCategory(Request $request, Category $category): RedirectResponse
    {
        Gate::authorize('taxonomy.manage');
        $data = $this->validateCategory($request, $category);
        unset($data['slug']);

        if ($category->isPolitics()) {
            unset($data['parent_id']);
        }
        if (isset($data['parent_id']) && (int) $data['parent_id'] === $category->id) {
            throw ValidationException::withMessages(['parent_id' => 'A section cannot be its own parent.']);
        }

        $category->update($data);
        $this->audit->record('taxonomy.category_updated', $category);
        $this->cache->bump();

        return back()->with('message', 'Section updated.');
    }

    public function storeTag(Request $request): RedirectResponse
    {
        Gate::authorize('taxonomy.manage');
        $data = $request->validate(['name' => ['required', 'string', 'max:80'], 'description' => ['nullable', 'string', 'max:500']]);
        $slug = Str::slug($data['name']);
        if ($slug === '' || Tag::query()->where('slug', $slug)->exists()) {
            throw ValidationException::withMessages(['name' => 'A tag with this name already exists.']);
        }
        $tag = Tag::create($data + ['slug' => $slug]);
        $this->audit->record('taxonomy.tag_created', $tag);

        return back()->with('message', 'Tag created.');
    }

    public function updateTag(Request $request, Tag $tag): RedirectResponse
    {
        Gate::authorize('taxonomy.manage');
        $data = $request->validate(['name' => ['required', 'string', 'max:80'], 'description' => ['nullable', 'string', 'max:500']]);
        $tag->update($data);
        $this->audit->record('taxonomy.tag_updated', $tag);
        $this->cache->bump();

        return back()->with('message', 'Tag updated.');
    }

    private function validateCategory(Request $request, ?Category $category = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'slug' => [$category ? 'nullable' : 'nullable', 'string', 'max:100', 'regex:/^[a-z0-9-]*$/'],
            'description' => ['required', 'string', 'max:500'],
            'parent_id' => ['nullable', 'integer', Rule::exists('categories', 'id')->whereNull('parent_id')],
            'position' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ]) + ['position' => 0];
    }

    private function assertSlugAvailable(string $slug): void
    {
        // An editorial section's address (/sections/<slug>, config/editorial_sections.php) is reserved too: a new section
        // of that name would take its page over.
        $reserved = [...self::RESERVED_SLUGS, ...array_map('strval', array_keys(\App\Support\EditorialSections::all()))];
        if ($slug === '' || in_array($slug, $reserved, true) || Category::query()->where('slug', $slug)->exists()) {
            throw ValidationException::withMessages(['slug' => 'This web address is reserved or already used.']);
        }
    }
}
