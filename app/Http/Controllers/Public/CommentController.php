<?php

namespace App\Http\Controllers\Public;

use App\Models\Article;
use App\Models\Comment;
use App\Models\CommentReport;
use App\Models\CommentThread;
use App\Models\Setting;
use App\Services\Comments\CommentGuard;
use App\Services\Comments\TurnstileVerifier;
use App\Support\ArticleSlug;
use App\Support\CommentText;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Reader comments and reports. Privacy defaults: the email address is required but only a keyed one-way
 * code of it is stored (never the address, never shown); the network address is stored the same way.
 * A first comment from an email address always waits for a moderator; see CommentGuard for the defences.
 */
class CommentController
{
    public function __construct(private readonly CommentGuard $guard, private readonly TurnstileVerifier $turnstile) {}

    public function store(Request $request, string $slug): RedirectResponse
    {
        $article = $this->article($slug);

        // Honeypot: pretend success, store nothing.
        if (filled($request->input('website'))) {
            return $this->done($article, 'Thank you. Your comment will appear after a moderator has checked it.');
        }
        if (CommentThread::isClosed($article)) {
            throw $this->refuse($article, 'Comments on this story are closed.');
        }

        $data = $request->validateWithBag('comment', [
            'display_name' => ['required', 'string', 'min:2', 'max:'.(int) config('comments.name_max', 60), 'not_regex:/https?:|www\.|@/i'],
            'email' => ['required', 'string', 'email:rfc', 'max:255'],
            'body' => ['required', 'string', 'min:'.(int) config('comments.body_min', 5), 'max:'.(int) config('comments.body_max', 2000)],
            'guidelines' => ['accepted'],
            'parent_id' => ['nullable', 'integer', Rule::exists('comments', 'id')
                ->where('article_id', $article->id)->where('status', Comment::APPROVED)->whereNull('parent_id')],
            'form_token' => ['nullable', 'string', 'max:200'],
            'pow' => ['nullable', 'string', 'max:20'],
        ], [
            'display_name.not_regex' => 'Please use a display name without links or email addresses.',
            'parent_id.exists' => 'The comment you are replying to is no longer available.',
            'guidelines.accepted' => 'Please confirm that you will follow the house rules.',
        ]);

        $name = CommentText::clean($data['display_name']);
        $body = CommentText::clean($data['body']);
        if (mb_strlen($name) < 2 || mb_strlen($body) < (int) config('comments.body_min', 5)) {
            throw $this->refuse($article, 'Please write a little more.', 'body');
        }

        $token = (string) ($data['form_token'] ?? '');
        match ($this->guard->verifyToken($token, $article)) {
            CommentGuard::TOKEN_TOO_FAST => throw $this->refuse($article, 'That was very quick. Please check your comment and send it again.'),
            CommentGuard::TOKEN_EXPIRED => throw $this->refuse($article, 'This form was open for a long time. Please send your comment again.'),
            CommentGuard::TOKEN_FORGED => throw $this->refuse($article, 'Your comment could not be sent. Please reload the page and try again.'),
            default => null,
        };

        $emailHash = $this->guard->emailHash($data['email']);
        $ipHash = $this->guard->ipHash($request->ip());

        if ($this->guard->isBanned($emailHash, $ipHash)) {
            throw $this->refuse($article, 'We cannot accept comments from you. If you think this is a mistake, please use the contact page.');
        }
        if (($wait = $this->guard->secondsUntilAllowed($emailHash, $ipHash)) > 0) {
            throw $this->refuse($article, 'You are commenting too quickly. Please wait '.self::duration($wait).' and try again.');
        }
        if ($this->guard->isBlocked($body.' '.$name)) {
            throw $this->refuse($article, 'Your comment breaks the house rules and cannot be published.');
        }
        $bodyHash = CommentText::fingerprint($body);
        if ($this->guard->isRepeat($bodyHash, $emailHash, $ipHash)) {
            throw $this->refuse($article, 'You have already posted this comment.');
        }
        if (! $this->guard->consumeToken($token)) {
            throw $this->refuse($article, 'This form was already sent. Please reload the page to write another comment.');
        }

        $powSolved = $this->guard->powEnabled() && $this->guard->verifyPow($token, $data['pow'] ?? null);
        $reasons = $this->guard->holdReasons($body, $name, $emailHash, $bodyHash, $powSolved);
        if ($this->turnstile->enabled() && ! $this->turnstile->verify($request->input('cf-turnstile-response'), $request->ip())) {
            $reasons[] = 'turnstile';
        }

        $comment = Comment::create([
            'article_id' => $article->id,
            'parent_id' => $data['parent_id'] ?? null,
            'display_name' => $name,
            'body' => $body,
            'status' => $reasons === [] ? Comment::APPROVED : Comment::PENDING,
            'held_reason' => $reasons === [] ? null : implode(',', $reasons),
            'email_hash' => $emailHash,
            'ip_hash' => $ipHash,
            'body_hash' => $bodyHash,
        ]);
        $this->guard->recordAttempt($emailHash, $ipHash);

        return $comment->status === Comment::APPROVED
            ? redirect()->to($article->url().'#comment-'.$comment->id)->with('comment', 'Thank you. Your comment is published.')
            : $this->done($article, 'Thank you. Your comment will appear after a moderator has checked it.');
    }

    public function report(Request $request, Comment $comment): RedirectResponse
    {
        $article = Article::query()->visible()->whereKey($comment->article_id)->firstOrFail();
        abort_unless($this->available($article) && $comment->status === Comment::APPROVED, 404);
        $thanks = redirect()->to($article->url().'#comments')->with('comment', 'Thank you. A moderator will look at this comment.');

        if (filled($request->input('website'))) {
            return $thanks;
        }
        $data = $request->validateWithBag('report', ['reason' => ['required', Rule::in(array_keys(CommentReport::REASONS))]]);

        try {
            CommentReport::create(['comment_id' => $comment->id, 'reason' => $data['reason'], 'reporter_hash' => $this->guard->ipHash($request->ip())]);
        } catch (UniqueConstraintViolationException) {
            return $thanks; // one report per reader per comment
        }

        $open = $comment->reports()->whereNull('reviewed_at')->count();
        $update = ['report_count' => $open];
        if ($open >= max(1, (int) config('comments.report_threshold', 3))) {
            $update += ['status' => Comment::PENDING, 'held_reason' => 'reported'];
        }
        $comment->update($update);

        return $thanks;
    }

    private function article(string $slug): Article
    {
        $article = Article::query()->visible()->where('slug', $slug)->first()
            ?? Article::query()->visible()->whereKey(ArticleSlug::articleIdForOldSlug($slug))->firstOrFail();
        abort_unless($this->available($article), 404);

        return $article;
    }

    private function available(Article $article): bool
    {
        return $article->comments_enabled && Setting::get('features.comments', false);
    }

    private function done(Article $article, string $message): RedirectResponse
    {
        return redirect()->to($article->url().'#comments')->with('comment', $message);
    }

    private function refuse(Article $article, string $message, string $field = 'body'): ValidationException
    {
        return ValidationException::withMessages([$field => $message])->errorBag('comment')->redirectTo($article->url().'#comment-form');
    }

    private static function duration(int $seconds): string
    {
        return $seconds < 90 ? $seconds.' seconds' : (int) ceil($seconds / 60).' minutes';
    }
}
