<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Badge;
use App\Models\Banner;
use App\Models\District;
use App\Models\ExamCategory;
use App\Models\Grade;
use App\Models\Level;
use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\Reward;
use App\Models\School;
use App\Models\State;
use App\Models\Student;
use App\Models\SubDistrict;
use App\Models\Subject;
use App\Models\Subscription;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * The catch-all for admin-panel records that have no rules of their own -
 * classes, subjects, topics, exam categories, banners, schools, geography, levels,
 * badges, rewards, plans, prices, subscriptions and editing a student's profile.
 *
 * Content editors maintain the taxonomy questions hang off; only administrators
 * change the reward economy or the school master list, because those affect every
 * student at once.
 *
 * ABILITIES is the one list of who changes what. The panel's routes and buttons read
 * it through the `manage-records` gate, the AI connector through PanelForm.
 */
final class AdminPolicy
{
    /** @var array<class-string<Model>, 'manageTaxonomy'|'manageSystem'> */
    private const ABILITIES = [
        Grade::class => 'manageTaxonomy',
        Subject::class => 'manageTaxonomy',
        Topic::class => 'manageTaxonomy',
        // These reach every student at once.
        ExamCategory::class => 'manageSystem',
        Banner::class => 'manageSystem',
        Level::class => 'manageSystem',
        Badge::class => 'manageSystem',
        Reward::class => 'manageSystem',
        School::class => 'manageSystem',
        // A child's details and their family's login.
        Student::class => 'manageSystem',
        State::class => 'manageSystem',
        District::class => 'manageSystem',
        SubDistrict::class => 'manageSystem',
        // Money and what it buys - the panel does not show editors these at all.
        Plan::class => 'manageSystem',
        PlanPrice::class => 'manageSystem',
        Subscription::class => 'manageSystem',
    ];

    /**
     * May this user create, change or delete records of this kind?
     *
     * @param  class-string<Model>  $model
     */
    public static function allows(User $user, string $model): bool
    {
        $policy = new self;
        $ability = self::ABILITIES[$model] ?? throw new InvalidArgumentException("AdminPolicy does not cover {$model}.");

        return $policy->before($user, $ability)
            ?? ($ability === 'manageTaxonomy' ? $policy->manageTaxonomy($user) : $policy->manageSystem($user));
    }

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
