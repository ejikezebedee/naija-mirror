<?php

namespace App\Http\Controllers\Admin;

use App\Models\Product;
use App\Models\ProductQuestion;
use App\Models\ProductReview;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use App\Support\Tables;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Reviews wait here until a colleague approves them. Nobody on the staff can write or change one. Questions are the shop's own words. */
final class ShopCareController
{
    public function __construct(private readonly AuditLogger $audit, private readonly ContentCache $cache) {}

    public function reviews(): View
    {
        $this->allow('shop.marketing', 'product_reviews');

        return view('admin.shop.reviews', ['waiting' => ProductReview::query()->with('product')->where('status', ProductReview::WAITING)->orderBy('id')->get(),
            'decided' => ProductReview::query()->with(['product', 'decider'])->where('status', '!=', ProductReview::WAITING)->orderByDesc('decided_at')->orderByDesc('id')->paginate(50)]);
    }

    public function decide(Request $request, ProductReview $review): RedirectResponse
    {
        $this->allow('shop.marketing', 'product_reviews');
        $data = $request->validate(['do' => ['required', Rule::in(['approve', 'refuse'])], 'seen' => ['required', 'string']], ['seen.*' => 'Open the page again and read the review first.']);
        $approve = $data['do'] === 'approve';
        DB::transaction(function () use ($review, $data, $approve, $request): void {
            $locked = ProductReview::query()->whereKey($review->id)->lockForUpdate()->firstOrFail();
            if (! hash_equals($locked->seen(), $data['seen'])) {
                throw ValidationException::withMessages(['seen' => 'The buyer changed this review after you opened the page. Read it again, then decide.']);
            }
            $locked->update(['status' => $approve ? ProductReview::APPROVED : ProductReview::REFUSED, 'decided_by' => $request->user()->id, 'decided_at' => now()]);
            $this->audit->record($approve ? 'shop.review_approved' : 'shop.review_refused', $locked, ['product' => $locked->product?->name, 'stars' => $locked->stars]);
        });
        $this->cache->bump();

        return redirect()->route('admin.shop.reviews')->with('message', $approve ? 'The review is on the product’s page.' : 'The review is not shown.');
    }

    public function questions(): View
    {
        $this->allow('shop.manage', 'product_questions');

        return view('admin.shop.questions', ['questions' => ProductQuestion::query()->with('product')->orderBy('product_id')->orderBy('id')->get(), 'products' => Product::query()->whereNull('archived_at')->orderBy('name')->pluck('name', 'id')]);
    }

    public function ask(Request $request): RedirectResponse
    {
        $this->allow('shop.manage', 'product_questions');

        return $this->answer($request, new ProductQuestion);
    }

    public function change(Request $request, ProductQuestion $question): RedirectResponse
    {
        $this->allow('shop.manage', 'product_questions');

        return $this->answer($request, $question);
    }

    public function remove(ProductQuestion $question): RedirectResponse
    {
        $this->allow('shop.manage', 'product_questions');
        $question->delete();
        $this->audit->record('shop.question_deleted', $question, ['question' => $question->question]);
        $this->cache->bump();

        return redirect()->route('admin.shop.questions')->with('message', 'Deleted.');
    }

    private function answer(Request $request, ProductQuestion $question): RedirectResponse
    {
        $data = $request->validate(['product_id' => ['nullable', 'integer', Rule::exists('products', 'id')], 'question' => ['required', 'string', 'max:200'], 'answer' => ['required', 'string', 'max:3000']]);
        $question->fill(['product_id' => $data['product_id'] ?? null, 'question' => trim($data['question']), 'answer' => trim($data['answer'])])->save();
        $this->audit->record('shop.question_saved', $question, ['question' => $question->question]);
        $this->cache->bump();

        return redirect()->route('admin.shop.questions')->with('message', 'Saved. Buyers can read it now.');
    }

    private function allow(string $right, string $table): void
    {
        abort_unless(Tables::ready($table), 404);
        Gate::authorize($right);
    }
}
