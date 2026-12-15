<?php

namespace App\Http\Controllers\Public;

use App\Models\Article;
use App\Models\Comment;
use App\Models\CommentReport;
use App\Models\CommentThread;
use App\Models\Setting;
use App\Services\AuditLogger;
use App\Services\Comments\CommentGuard;
use App\Services\Comments\TurnstileVerifier;
use App\Support\ArticleSlug;
use App\Support\CommentText;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Reader comments and reports. Privacy defaults: the email address is required but only a keyed one-way
 * code of it is stored (never the address, never shown); the network address is stored the same way.
 * A first comment from an email address always waits for a moderator; see CommentGuard for the defences.
 */
class CommentController
{
    private const NAME_PATTERN = '/https?:|www\.|@/i';

    private const NAME_MESSAGE = 'Please use a display name without links or email addresses.';

    public function __construct(
        private readonly CommentGuard $guard,
        private readonly TurnstileVerifier $turnstile,
        private readonly AuditLogger $audit,
    ) {}

    private const HELD = 'Thank you. Your comment will appear after a moderator has checked it.';

    public function store(Request $request, string $slug): RedirectResponse
    {
        $article = $this->article($slug);

        // Honeypot: pretend success, store nothing.
        if (filled($request->input('website'))) {
            return $this->done($article, self::HELD);
        }
        if (CommentThread::isClosed($article)) {
            throw $this->refuse($article, 'Comments on this story are closed.');
        }

        $readerHash = $request->session()->get('reader_hash');
        $data = $request->validateWithBag('comment', [
            'display_name' => ['required', 'string', 'min:2', 'max:'.(int) config('comments.name_max', 60), 'not_regex:'.self::NAME_PATTERN],
            'email' => $readerHash ? ['exclude'] : ['required', 'string', 'email:rfc', 'max:255'],
            'body' => ['required', 'string', 'min:'.(int) config('comments.body_min', 5), 'max:'.(int) config('comments.body_max', 2000)],
            'guidelines' => ['accepted'],
            'parent_id' => ['nullable', 'integer', Rule::exists('comments', 'id')
                ->where('article_id', $article->id)->where('status', Comment::APPROVED)->whereNull('parent_id')],
            'form_token' => ['nullable', 'string', 'max:200'],
            'pow' => ['nullable', 'string', 'max:20'],
        ], [
            'display_name.not_regex' => self::NAME_MESSAGE,
            'parent_id.exists' => 'The comment you are replying to is no longer available.',
            'guidelines.accepted' => 'Please confirm that you will follow the house rules.',
        ]);

        $name = CommentText::clean($data['display_name']);
        $body = CommentText::clean($data['body']);
        // The name rule again on the cleaned and normalised name: invisible characters cannot hide a link or address.
        $checkedName = CommentText::forChecks($name);
        if (preg_match(self::NAME_PATTERN, $checkedName) || CommentText::linkCount($checkedName) > 0 || CommentText::looksLikePersonalData($checkedName)) {
            throw $this->refuse($article, self::NAME_MESSAGE, 'display_name');
        }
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

        $emailHash = $readerHash ?? $this->guard->emailHash($data['email']);
        $ipHash = $this->guard->ipHash($request->ip());
        $netHash = $this->guard->netHash($request->ip());

        // A banned commenter goes through every check below exactly like anyone else (same limits, same answers,
        // also to a repeat a moment later) and only at the very end is nothing stored, so the form cannot be used
        // to find out whether an email address or network is banned.
        $banned = $this->guard->isBanned($emailHash, $ipHash, $netHash);
        if ($this->guard->isBlocked($body.' '.$name)) {
            throw $this->refuse($article, 'Your comment breaks the house rules and cannot be published.');
        }
        $bodyHash = CommentText::fingerprint($body);
        if ($repeatedAt = $this->guard->repeatedAt($bodyHash, $emailHash)) {
            // A second send of the same comment moments later (double click, reload) is not an error.
            if ($repeatedAt->gt(now()->subMinutes(2))) {
                return $this->done($article, 'Thank you. We already have this comment.');
            }
            throw $this->refuse($article, 'You have already posted this comment.');
        }

        $limits = $this->guard->reserve($emailHash, $ipHash);
        if ($limits['wait'] > 0) {
            throw $this->refuse($article, 'You are commenting too quickly. Please wait '.self::duration($limits['wait']).' and try again.');
        }
        if (! $this->guard->isTrusted($emailHash, $name) && $this->guard->queueIsFull()) {
            throw $this->refuse($article, 'Comments from new commenters are paused for a while because many comments are waiting for a moderator. Please try again later.');
        }

        $powSolved = $this->guard->powEnabled() && $this->guard->verifyPow($token, $data['pow'] ?? null);
        $reasons = $this->guard->holdReasons($body, $name, $emailHash, $bodyHash, $powSolved);
        if ($limits['hold']) {
            $reasons[] = 'busy_network';
        }
        if ($this->turnstile->enabled()) {
            $answer = $request->input('cf-turnstile-response');
            if (! is_string($answer) || ! $this->turnstile->verify($answer, $request->ip())) {
                $reasons[] = 'turnstile';
            }
        }
        if ($reasons !== [] && ! $this->guard->queueAllows($netHash)) {
            throw $this->refuse($article, 'Many comments from your network are waiting for a moderator. Please try again later.');
        }

        if (! $this->guard->claimBody($emailHash, $bodyHash)) {
            throw $this->refuse($article, 'You have already posted this comment.');
        }
        if (! $this->guard->consumeToken($token)) {
            Cache::forget("comments:body:$emailHash:$bodyHash");
            throw $this->refuse($article, 'This form was already sent. Please reload the page to write another comment.');
        }
        if ($banned) {
            return $this->done($article, self::HELD); // nothing stored
        }

        $comment = Comment::create([
            'article_id' => $article->id,
            'parent_id' => $data['parent_id'] ?? null,
            'display_name' => $name,
            'body' => $body,
            'status' => $reasons === [] ? Comment::APPROVED : Comment::PENDING,
            'held_reason' => $reasons === [] ? null : implode(',', array_unique($reasons)),
            'email_hash' => $emailHash,
            'ip_hash' => $ipHash,
            'net_hash' => $netHash,
            'body_hash' => $bodyHash,
        ]);

        if ($readerHash && $request->session()->get('reader_name') !== $name) {
            \Illuminate\Support\Facades\DB::table('reader_profiles')->where('email_hash', $readerHash)->update(['display_name' => $name]);
            $request->session()->put('reader_name', $name);
        }

        return $comment->status === Comment::APPROVED
            ? redirect()->to($article->url().'#comment-'.$comment->id)->with('comment', 'Thank you. Your comment is published.')
            : $this->done($article, self::HELD);
    }

    /**
     * A reader's report. Needs the page's signed form token (like the comment form). One report per reporter network
     * (IPv4 /24, IPv6 /48) per comment. A report counts towards hiding the comment only with a solved browser check,
     * once per page view, and while that network has not sent too many reports today; and a comment a moderator has
     * already checked and published is never hidden by reports again. Every report is still shown to moderators.
     */
    public function report(Request $request, Comment $comment): RedirectResponse
    {
        $article = Article::query()->visible()->whereKey($comment->article_id)->firstOrFail();
        abort_unless($this->available($article) && $comment->status === Comment::APPROVED, 404);
        $thanks = redirect()->to($article->url().'#comments')->with('comment', 'Thank you. A moderator will look at this comment.');

        if (filled($request->input('website'))) {
            return $thanks;
        }
        $data = $request->validateWithBag('report', [
            'reason' => ['required', Rule::in(array_keys(CommentReport::REASONS))],
            'form_token' => ['nullable', 'string', 'max:200'],
            'pow' => ['nullable', 'string', 'max:20'],
        ]);
        $token = (string) ($data['form_token'] ?? '');
        if ($this->guard->verifyToken($token, $article) !== CommentGuard::TOKEN_OK) {
            return redirect()->to($article->url().'#comments')->with('comment', 'Your report could not be sent. Please reload the page and try again.');
        }

        $reporter = $this->guard->reporterHash($request->ip());
        if ($comment->reports()->where('reporter_hash', $reporter)->exists()) {
            return $thanks; // one report per network per comment
        }
        $counted = (! $this->guard->powEnabled() || $this->guard->verifyPow($token, $data['pow'] ?? null))
            && $this->guard->claimReportToken($token) && $this->guard->reportCounts($reporter);

        try {
            CommentReport::create(['comment_id' => $comment->id, 'reason' => $data['reason'], 'reporter_hash' => $reporter, 'counted' => $counted]);
        } catch (UniqueConstraintViolationException) {
            return $thanks;
        }

        $open = $comment->reports()->whereNull('reviewed_at');
        $update = ['report_count' => (clone $open)->count()];
        // A moderator already checked and published this comment: reports only bring it to the Reported list.
        $hides = $comment->moderated_at === null
            && (clone $open)->where('counted', true)->count() >= max(1, (int) config('comments.report_threshold', 3));
        if ($hides) {
            $update += ['status' => Comment::PENDING, 'held_reason' => 'reported'];
        }
        $comment->update($update);
        if ($hides) {
            // Readers' reports hid it until a moderator decides; recorded without anyone's network address.
            $this->audit->record('comment.auto_hidden', $comment, ['article_id' => $comment->article_id, 'counted_reports' => $update['report_count']], null, false);
        }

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
