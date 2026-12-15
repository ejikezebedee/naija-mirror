<?php

namespace App\Services;

use App\Models\Article;
use App\Models\User;
use App\Notifications\NewsroomNotice;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Sends newsroom notifications. Failures are reported and never interrupt the work that triggered them.
 */
class NewsroomNotifier
{
    /** A story was sent for review: everyone who may approve it in its section, except whoever sent it. */
    public function reviewRequested(Article $article, User $by): void
    {
        $this->send(
            $this->staff()->filter(fn (User $u) => $u->id !== $by->id && $u->canAccessFor('articles.approve', $article->category_id ? (int) $article->category_id : null)),
            new NewsroomNotice('review_requested', $by->name.' sent "'.$article->title.'" for review', route('admin.edit', $article)),
        );
    }

    /** A review decision: tell the writer (unless they made it themselves). */
    public function reviewDecided(Article $article, User $by, bool $approved): void
    {
        $writer = User::query()->find($article->user_id);
        if ($writer !== null && $writer->id !== $by->id) {
            $this->send(collect([$writer]), new NewsroomNotice('review_decided',
                ($approved ? 'Approved: ' : 'Changes requested: ').'"'.$article->title.'" by '.$by->name, route('admin.edit', $article)));
        }
    }

    public function assignment(User $assignee, string $title, string $url): void
    {
        $this->send(collect([$assignee]), new NewsroomNotice('assignment', 'New assignment: '.$title, $url));
    }

    /** Readers' complaints and community reports go to the people who handle them (no reader data in the line). */
    public function toAbility(string $ability, string $kind, string $title, string $url): void
    {
        $this->send($this->staff()->filter(fn (User $u) => $u->canAccess($ability)), new NewsroomNotice($kind, $title, $url));
    }

    /**
     * Something changed on the person's own sign-in (a passkey, their authenticator, recovery codes, password): always
     * by email too (NewsroomNotice::via). $url: where the person checks it; their account page if not given.
     */
    public function security(User $user, string $title, ?string $url = null): void
    {
        $this->send(collect([$user]), new NewsroomNotice('security', $title, $url ?? route('admin.account')));
    }

    /** @return Collection<int, User> */
    private function staff(): Collection
    {
        return User::query()->where('is_active', true)->get()->filter(fn (User $u) => $u->role->isStaff())->values();
    }

    /** @param Collection<int, User> $users */
    private function send(Collection $users, NewsroomNotice $notice): void
    {
        // One person at a time: a failure for one (a mail problem) never stops the others' notices.
        foreach ($users as $user) {
            try {
                Notification::send($user, clone $notice);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
