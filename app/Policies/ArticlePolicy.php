<?php

namespace App\Policies;

use App\Enums\ArticleStatus;
use App\Models\Article;
use App\Models\User;

class ArticlePolicy
{
    public function view(User $user, Article $article): bool
    {
        return $user->canAccess('articles.library') || $this->owns($user, $article);
    }

    public function create(User $user): bool
    {
        return $user->canAccess('articles.create');
    }

    /** Authors may edit only their own drafts and submissions; editors may edit anything. */
    public function update(User $user, Article $article): bool
    {
        if ($user->canAccessFor('articles.edit-any', $article->category_id) || $this->ownAiStory($user, $article)) {
            return true;
        }

        return $user->canAccess('articles.create')
            && $this->owns($user, $article)
            && in_array($article->status, [ArticleStatus::Draft, ArticleStatus::Review], true);
    }

    /** Approval must come from someone other than the author when independent approval is on. */
    public function approve(User $user, Article $article): bool
    {
        if (! $user->canAccessFor('articles.approve', $article->category_id)) {
            return false;
        }

        return ! config('newsroom.independent_approval') || ! $this->owns($user, $article);
    }

    public function publish(User $user, Article $article): bool
    {
        return $user->canAccessFor('articles.publish', $article->category_id) || $this->ownAiStory($user, $article);
    }

    /**
     * Signing off a fact-check verdict: always a second person, never the story's author nor the person who saved the
     * verdict, whatever newsroom.independent_approval says (SEC-M2; ArticleWorkflow::signOffFactCheck checks again).
     */
    public function factCheck(User $user, Article $article): bool
    {
        $saver = $article->factCheck?->saved_by;

        return $user->canAccess('articles.fact-check') && ! $this->owns($user, $article)
            && ($saver === null || (int) $saver !== (int) $user->id);
    }

    /**
     * Live updates on a public article go straight to readers, so only editors may post them.
     * Authors may prepare updates on their own live article before it is published.
     */
    public function postLiveUpdate(User $user, Article $article): bool
    {
        if ($user->canAccessFor('articles.edit-any', $article->category_id)) {
            return true;
        }

        return $user->canAccess('articles.live') && $this->owns($user, $article) && ! $article->status->isPublicState();
    }

    public function endLive(User $user, Article $article): bool
    {
        return $user->canAccessFor('articles.edit-any', $article->category_id);
    }

    public function manageCorrections(User $user, Article $article): bool
    {
        return $user->canAccessFor('articles.edit-any', $article->category_id) || $this->ownAiStory($user, $article);
    }

    public function manageSources(User $user, Article $article): bool
    {
        return $this->update($user, $article) || $user->canAccess('articles.verify-sources');
    }

    /** The automated newsroom's system account, on a story it wrote itself (never on a person's story). */
    private function ownAiStory(User $user, Article $article): bool
    {
        return $user->is_system && $user->canAccess('newsroom.ai_publish') && $article->ai_generated && $this->owns($user, $article);
    }

    private function owns(User $user, Article $article): bool
    {
        return (int) $article->user_id === (int) $user->id;
    }
}
