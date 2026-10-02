<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Question;
use App\Models\User;

/**
 * Who may work on the question bank.
 *
 * Content editors write and edit questions; only an administrator may publish one
 * or take it off the feed. That split is the point: writing a question and
 * deciding thousands of students should see it are different decisions.
 */
final class QuestionPolicy
{
    public function before(User $user, string $ability): ?bool
    {
        return $user->hasRole('super_admin') ? true : null;
    }

    public function viewAny(User $user): bool
    {
        return $this->isEditor($user);
    }

    public function create(User $user): bool
    {
        return $this->isEditor($user);
    }

    public function update(User $user, Question $question): bool
    {
        return $this->isEditor($user);
    }

    /** Archiving retires a question; the answers already given still reference it. */
    public function delete(User $user, Question $question): bool
    {
        return $user->hasRole('admin');
    }

    /**
     * Removing a question for good. Admin-only like archiving, and further
     * limited by Question::isPermanentlyDeletable() - never used, never
     * published, never verified.
     */
    public function forceDelete(User $user, Question $question): bool
    {
        return $user->hasRole('admin') && $question->isPermanentlyDeletable();
    }

    /** Putting a question in front of students, or pulling it back. */
    public function publish(User $user, Question $question): bool
    {
        return $user->hasRole('admin');
    }

    /**
     * Marking a question checked - wording, options and answer key. An editor's
     * job as much as an admin's: it is reviewing content, not deciding who
     * sees it, which is what `publish` guards.
     */
    public function verify(User $user, Question $question): bool
    {
        return $this->isEditor($user);
    }

    private function isEditor(User $user): bool
    {
        return $user->hasAnyRole(['admin', 'content_editor']);
    }
}
