<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ArticleKind;
use App\Enums\ArticleStatus;
use App\Models\Article;
use App\Models\Category;
use App\Models\Media;
use App\Models\User;
use App\Services\Editorial\ArticleWorkflow;
use App\Services\Media\VideoLinks;
use App\Support\TikTok;
use App\Support\VideoLink;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * "Post a video": a story made from a YouTube or TikTok link in one short form. The link is checked and reduced to its
 * canonical form (App\Services\Media\VideoLinks, TikTok short links opened on the server), the title and channel name
 * are read from the platform's oEmbed endpoint, or for TikTok from the video's page when oEmbed leaves them out (the
 * person can change the headline; a TikTok caption is offered as the short text), the thumbnail becomes the lead
 * photo through the normal image pipeline when that works, and the story is written through ArticleWorkflow like every
 * other story: who may publish, approvals and every editorial rule are decided there. The uploaded-video studio
 * (VideoController) is a different feature.
 *
 * Permission: articles.create (as "Write article"); publishing needs articles.publish, checked by ArticleWorkflow.
 */
class VideoLinkController
{
    /** A link the same person posted this many minutes ago or less is not posted again (a double press). */
    private const REPEAT_MINUTES = 10;

    /** Refused as a headline: a link on its own (the owner once pasted the video link there). */
    public const LINK_AS_HEADLINE = 'Type a headline in words; the link goes in the Video link box';

    public function __construct(
        private readonly ArticleWorkflow $workflow,
        private readonly VideoLinks $videos,
    ) {}

    public function create(Request $request): View
    {
        Gate::authorize('create', Article::class);
        $user = $request->user();

        return view('admin.articles.video-link', [
            'categories' => Category::query()->with('parent')->orderBy('position')->get(),
            'defaultCategory' => $this->defaultCategory($user),
            'canPublishNow' => self::mayPublishNow($user),
        ]);
    }

    /** The video's platform, title and caption for the form, looked up when a link is pasted (admin.js). */
    public function lookup(Request $request): JsonResponse
    {
        Gate::authorize('create', Article::class);
        $data = $request->validate(['video_url' => ['required', 'string', 'max:500']]);

        try {
            $video = $this->videos->resolve($data['video_url']);
        } catch (ValidationException $e) {
            return response()->json(['ok' => false, 'message' => (string) collect($e->errors())->flatten()->first()], 422);
        }
        $details = $this->videos->details($video);

        return response()->json([
            'ok' => true,
            'platform' => $video->platformName(),
            'url' => $video->url,
            'title' => $details['title'],
            'author' => $details['author'],
            'text' => $details['text'],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', Article::class);
        $user = $request->user();
        $data = $request->validate([
            'video_url' => ['required', 'string', 'max:500'],
            'title' => ['nullable', 'string', 'max:200'],
            'text' => ['nullable', 'string', 'max:5000'],
            'category_id' => ['required', 'integer', 'exists:categories,id'],
            'publish_action' => ['nullable', 'in:publish,review,draft,lookup'],
        ], [
            'video_url.required' => 'Paste the link to the YouTube or TikTok video.',
            'category_id.required' => 'Choose a section.',
            'category_id.exists' => 'Choose a section from the list.',
            'title.max' => 'The headline can be at most 200 characters.',
        ]);

        $action = $data['publish_action'] ?? null;
        $title = trim((string) ($data['title'] ?? ''));
        if (self::isOnlyALink($title)) {
            // "Fill in from the link" replaces it with the video's title; saving is refused with a plain message.
            if ($action !== 'lookup') {
                throw ValidationException::withMessages(['title' => self::LINK_AS_HEADLINE]);
            }
            $title = '';
        }

        $video = $this->videos->resolve($data['video_url']);

        // A second press of the button (a slow connection, a double tap) must not post the same video twice.
        if ($action !== 'lookup') {
            $recent = Article::query()->where('user_id', $user->id)->where('video_url', $video->url)
                ->where('created_at', '>=', now()->subMinutes(self::REPEAT_MINUTES))->latest('id')->first();
            if ($recent !== null) {
                return redirect()->route('admin.edit', $recent)->with('message', 'This video was already posted a moment ago, so it was not posted again. Here is the story.');
            }
        }

        $details = $this->videos->details($video);
        $typedText = trim((string) ($data['text'] ?? ''));

        // "Fill in from the link" (the form without JavaScript): show the form again with the headline (and, for TikTok,
        // the caption as the short text) filled in, for the person to check and change.
        if ($action === 'lookup') {
            return redirect()->route('admin.post-video')->withInput([
                'video_url' => $video->url,
                'title' => $title !== '' ? $title : $details['title'],
                'text' => $typedText !== '' ? (string) $data['text'] : $details['text'],
                'category_id' => $data['category_id'],
            ])->with('message', $details['title'] !== ''
                ? 'Found the '.$video->platformName().' video. Check the headline, then publish or save.'
                : 'The link is a '.$video->platformName().' video, but its title could not be read. Type a headline, then publish or save.');
        }

        if ($title === '') {
            $title = $details['title'];
        }
        if ($title === '') {
            throw ValidationException::withMessages(['title' => 'Write a headline. The video\'s title could not be read from '.$video->platformName().'.']);
        }

        $status = match ($action) {
            'publish' => ArticleStatus::Published,
            'review' => ArticleStatus::Review,
            default => ArticleStatus::Draft,
        };
        $text = trim((string) preg_replace('/\r\n?/', "\n", (string) ($data['text'] ?? '')));
        $credit = 'Video: '.($details['author'] !== '' ? $details['author'] : $video->platformName());

        $input = [
            'category_id' => (int) $data['category_id'],
            'title' => $title,
            'excerpt' => $text !== ''
                ? Str::limit((string) preg_replace('/\s+/u', ' ', $text), 300)
                : 'Watch the video'.($details['author'] !== '' ? ' by '.$details['author'] : '').'.',
            // Plain text (no formatting): the person's words, then the credit line.
            'body' => ($text !== '' ? $text."\n\n" : '').$credit,
            'body_format' => 'text',
            'kind' => ArticleKind::News->value,
            'status' => $status->value,
            'video_url' => $video->url,
            'lead_media_id' => null,
            // A story that is only a video and a credit line has no words for search engines: it is kept out of them
            // (noindex, no sitemap) until someone adds text in the editor and ticks "Allow search indexing".
            'indexable' => $text !== '',
        ];

        // Every editorial rule first (who may publish in this section, approvals, embargoes), so a refused story does
        // not leave a copied picture behind in the library.
        $this->workflow->assertMayCreate($user, $input);

        // The thumbnail is the lead photo only when it went through the image pipeline and, for a story going public,
        // was approved; otherwise the story has no photo (the player then has no poster).
        $photo = $this->videos->importThumbnail($video, $details['thumbnails'], $user, $title, $credit);
        if ($photo !== null && $status->isPublicState() && $photo->status !== Media::APPROVED) {
            $photo = null;
        }

        $article = $this->workflow->create($user, ['lead_media_id' => $photo?->id] + $input);

        $message = match ($article->status) {
            ArticleStatus::Published => 'Published. The video story is live on the site now.',
            ArticleStatus::Review => 'Saved and sent for review. It is not public yet.',
            default => 'Saved as a draft. It is not public yet.',
        };

        if ($photo === null) {
            $message .= ' No photo was added from the video.';
        }
        if (! $article->indexable) {
            $message .= ' Search engines will not list it until it has some words of its own: add a few sentences in the editor and tick "Allow search indexing".';
        }

        return redirect()->route('admin.edit', $article)->with('message', $message);
    }

    /**
     * True when the headline is nothing but a web address: one word that starts with a scheme or "www.", is a site
     * address followed by a path (tiktok.com/@name/...), or is a YouTube or TikTok link.
     */
    private static function isOnlyALink(string $title): bool
    {
        if ($title === '' || preg_match('/\s/u', $title) === 1) {
            return false;
        }

        return preg_match('~^(?:[a-z][a-z0-9+.-]*://|www\.)~i', $title) === 1
            // site.example/page; "4.5/5" or "₦1.2k/litre" is not an address (the last dotted part must be letters).
            || preg_match('~^(?:[\p{L}\p{N}-]++\.)++\p{L}{2,}+/~u', $title) === 1
            || VideoLink::fromUrl($title) !== null
            || TikTok::isShortLink($title);
    }

    /** "Publish now" is offered when a save would publish at once: single-editor mode, for editors who may approve. */
    private static function mayPublishNow(User $user): bool
    {
        return $user->canAccessAnywhere('articles.publish') && ! config('newsroom.independent_approval') && $user->canAccessAnywhere('articles.approve');
    }

    /** The section of this person's most recent story, else Nigeria, else the first section. */
    private function defaultCategory(User $user): ?int
    {
        $id = Article::query()->where('user_id', $user->id)->latest('id')->value('category_id')
            ?? Category::query()->where('slug', 'nigeria')->value('id')
            ?? Category::query()->orderBy('position')->value('id');

        return $id === null ? null : (int) $id;
    }
}
