<?php

namespace App\Http\Controllers\Admin;

use App\Models\Category;
use App\Models\SponsoredRequest;
use App\Services\AuditLogger;
use App\Services\Editorial\ArticleWorkflow;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Advertisers' requests for sponsored articles. Commercial staff and editors see them and may decline; an editor
 * (articles.create, checked by ArticleWorkflow) turns one into a DRAFT of kind "Sponsored" naming the advertiser as
 * sponsor. From there it is an ordinary story: edited, reviewed, approved and published only through the editorial
 * gates, and always labelled "Sponsored" with the sponsor's name.
 */
class SponsoredRequestController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(): View
    {
        Gate::authorize('ads.sponsored');

        return view('admin.ads.sponsored', [
            'requests' => SponsoredRequest::query()->with(['advertiser', 'campaign', 'article'])
                ->orderByRaw("CASE WHEN status = 'submitted' THEN 0 ELSE 1 END")->latest('id')->paginate(40),
            'sections' => Category::query()->with('parent')->orderBy('position')->get(),
        ]);
    }

    public function draft(Request $request, SponsoredRequest $sponsored, ArticleWorkflow $workflow): RedirectResponse
    {
        Gate::authorize('ads.sponsored');
        if ($sponsored->status !== 'submitted') {
            throw ValidationException::withMessages(['request' => 'This request has already been dealt with.']);
        }
        $data = $request->validate(['category_id' => ['required', 'integer', 'exists:categories,id']],
            ['category_id.required' => 'Choose the section the sponsored article will appear in.']);

        // Markdown, so the advertiser's link is a real (paid-marked) link; their own text is escaped so it cannot add links,
        // pictures or headings of its own. Editors format it from there.
        $body = self::escapeMarkdown(trim($sponsored->body));
        if ($sponsored->link_url) {
            $url = str_replace(['(', ')', ' '], ['%28', '%29', '%20'], $sponsored->link_url);
            $body .= "\n\n[".self::escapeMarkdown($sponsored->link_url).']('.$url.')';
        }
        $article = DB::transaction(function () use ($request, $sponsored, $workflow, $data, $body) {
            $claimed = SponsoredRequest::query()->whereKey($sponsored->id)->where('status', 'submitted')
                ->update(['status' => 'drafted', 'decided_by' => $request->user()->id, 'decided_at' => now()]);
            if ($claimed !== 1) {
                throw ValidationException::withMessages(['request' => 'This request has already been dealt with.']);
            }
            // The only way an article is written: ArticleWorkflow (checks articles.create and every editorial rule).
            $article = $workflow->create($request->user(), [
                'category_id' => (int) $data['category_id'],
                'title' => $sponsored->title,
                'excerpt' => Str::limit(preg_replace('/\s+/', ' ', $sponsored->body) ?? '', 240),
                'body' => $body,
                'body_format' => 'markdown',
                'kind' => 'sponsored',
                'sponsor' => $sponsored->advertiser->name,
                'status' => 'draft',
            ]);
            SponsoredRequest::query()->whereKey($sponsored->id)->update(['article_id' => $article->id]);

            return $article;
        });
        $this->audit->record('ads.sponsored_drafted', $sponsored, ['article' => $article->id], $request->user());

        return redirect()->route('admin.edit', $article)->with('message', 'Draft created and labelled "Sponsored" ('.$sponsored->advertiser->name.'). Edit it, then send it for review as usual.');
    }

    /**
     * Plain text as Markdown that cannot add formatting of its own: links, pictures, code, emphasis, heading and quote
     * characters are escaped anywhere, and list and rule markers at the start of a line, including after any number of
     * numbered-list prefixes ("1. - item", "1. 2) + item"). Numbered lists stay.
     */
    public static function escapeMarkdown(string $text): string
    {
        // CommonMark also ends a line at a lone CR; normalise first so every line start below is seen.
        $text = preg_replace('/\r\n?/', "\n", $text) ?? '';
        $text = preg_replace('/([\\\\`*_\[\]<#>])/', '\\\\$1', $text) ?? '';

        return preg_replace('/^(\s*(?:\d{1,9}[.)]\s+)*)([+=-])/m', '$1\\\\$2', $text) ?? '';
    }

    public function decline(Request $request, SponsoredRequest $sponsored): RedirectResponse
    {
        Gate::authorize('ads.sponsored');
        if ($sponsored->status !== 'submitted') {
            throw ValidationException::withMessages(['request' => 'This request has already been dealt with.']);
        }
        $reason = $request->validate(['reason' => ['required', 'string', 'max:500']], ['reason.required' => 'Say why, so the advertiser knows.'])['reason'];
        // Conditional update: the advertiser may withdraw, or an editor draft it, between the read and this write.
        $changed = SponsoredRequest::query()->whereKey($sponsored->id)->where('status', 'submitted')
            ->update(['status' => 'declined', 'decline_reason' => $reason, 'decided_by' => $request->user()->id, 'decided_at' => now()]);
        if ($changed !== 1) {
            throw ValidationException::withMessages(['request' => 'This request has already been dealt with.']);
        }
        $sponsored->refresh();
        $this->audit->record('ads.sponsored_declined', $sponsored, [], $request->user());

        return back()->with('message', 'Request declined. The advertiser sees your reason.');
    }
}
