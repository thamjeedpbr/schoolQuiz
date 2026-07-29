<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;

/**
 * The catch-all for admin-panel records that have no rules of their own -
 * classes, subjects, topics, schools, geography, levels, badges and rewards.
 *
 * Content editors maintain the taxonomy questions hang off; only administrators
 * change the reward economy or the school master list, because those affect every
 * student at once.
 */
final class AdminPolicy
{
    public function before(User $user, string $ability): ?bool
    {
        return $user->hasRole('super_admin') ? true : null;
    }

    /** Anyone who can reach the panel can read. */
    public function viewAny(User $user): bool
    {
        return $user->hasAnyRole(['admin', 'content_editor']);
    }

    public function manageTaxonomy(User $user): bool
    {
        return $user->hasAnyRole(['admin', 'content_editor']);
    }

    public function manageSystem(User $user): bool
    {
        return $user->hasRole('admin');
    }
}
