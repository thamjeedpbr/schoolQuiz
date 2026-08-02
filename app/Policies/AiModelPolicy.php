<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;

/**
 * Who may manage AI models and their API keys.
 *
 * Administrators only. Content editors can *use* a model to generate drafts -
 * that is gated by QuestionPolicy::create, same as the Excel import - but the
 * keys, and which models exist at all, are an admin decision.
 */
final class AiModelPolicy
{
    public function before(User $user, string $ability): ?bool
    {
        return $user->hasRole('super_admin') ? true : null;
    }

    public function viewAny(User $user): bool
    {
        return $user->hasRole('admin');
    }

    public function create(User $user): bool
    {
        return $user->hasRole('admin');
    }

    public function update(User $user): bool
    {
        return $user->hasRole('admin');
    }

    public function delete(User $user): bool
    {
        return $user->hasRole('admin');
    }
}
