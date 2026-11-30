<?php

namespace App\Http\Controllers\Admin\Politics;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Links articles to a political record so its public page can list related coverage. */
class CoverageController extends PoliticsController
{
    public function attach(Request $request, string $type, int $id): RedirectResponse
    {
        Gate::authorize('politics.manage');
        $def = Entities::get($type);
        $record = Entities::find($type, $id);

        $articleId = (int) $request->validate(['article_id' => ['required', 'integer', 'exists:articles,id']])['article_id'];
        $record->articles()->syncWithoutDetaching([$articleId]);
        $this->audit("politics.{$def['singular']}.article_linked", $record, ['article_id' => $articleId]);

        return $this->toEdit($type, $record, 'Article linked.');
    }

    public function detach(string $type, int $id, int $article): RedirectResponse
    {
        Gate::authorize('politics.manage');
        $def = Entities::get($type);
        $record = Entities::find($type, $id);

        $record->articles()->detach($article);
        $this->audit("politics.{$def['singular']}.article_unlinked", $record, ['article_id' => $article]);

        return $this->toEdit($type, $record, 'Article unlinked.');
    }
}
