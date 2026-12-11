<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Article;
use App\Models\Comment;
use App\Models\Setting;
use App\Services\Comments\CommentGuard;

/** Shared helpers for the reader-comment tests: a story open for comments and forms as a browser sends them. */
trait CommentTestHelpers
{
    protected Article $story;

    protected function setUpCommentStory(): void
    {
        Setting::put('features.comments', true);
        $this->story = $this->published($this->staff(Role::Editor), null, ['comments_enabled' => true, 'title' => 'Budget debate']);
    }

    protected function guard(): CommentGuard
    {
        return app(CommentGuard::class);
    }

    /** A form as a real browser sends it: a signed token from a few seconds ago and a solved browser check. */
    protected function form(array $overrides = [], ?Article $article = null, bool $solve = true): array
    {
        $article ??= $this->story;
        $now = now()->toImmutable();
        $this->travelTo($now->subSeconds(5));
        $token = $this->guard()->issueToken($article);
        $this->travelTo($now);

        return array_merge([
            'display_name' => 'Ada',
            'email' => 'ada@example.org',
            'body' => 'A thoughtful point about the budget.',
            'guidelines' => 1,
            'form_token' => $token,
            'pow' => $solve ? $this->solve($token) : '',
        ], $overrides);
    }

    protected function solve(string $token): string
    {
        for ($n = 0; ; $n++) {
            if ($this->guard()->verifyPow($token, (string) $n)) {
                return (string) $n;
            }
        }
    }

    protected function wrongAnswer(string $token): string
    {
        for ($n = 0; ; $n++) {
            if (! $this->guard()->verifyPow($token, (string) $n)) {
                return (string) $n;
            }
        }
    }

    protected function post_(array $data, ?Article $article = null, string $ip = '198.51.100.7')
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->post('/news/'.($article ?? $this->story)->slug.'/comments', $data);
    }

    /** Make an email address trusted: one earlier approved comment. */
    protected function trust(string $email = 'ada@example.org', string $name = 'Ada'): void
    {
        Comment::create(['article_id' => $this->story->id, 'display_name' => $name, 'body' => 'Earlier approved comment', 'status' => 'approved',
            'email_hash' => $this->guard()->emailHash($email), 'created_at' => now()->subDays(3)]);
    }

    /** A report as the page's report form sends it (the page token, and the browser check unless $solve is false). */
    protected function report(Comment $comment, string $ip, array $overrides = [], bool $solve = true)
    {
        $form = $this->form([], $this->story, $solve);

        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->post('/comments/'.$comment->id.'/report', array_merge([
            'reason' => 'abuse', 'form_token' => $form['form_token'], 'pow' => $form['pow'],
        ], $overrides));
    }

    protected function onlyNewComment(): Comment
    {
        return Comment::query()->latest('id')->firstOrFail();
    }

}
