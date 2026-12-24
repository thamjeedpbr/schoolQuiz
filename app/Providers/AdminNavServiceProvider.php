<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\Subscription;
use App\Models\SupportTicket;
use App\Support\AdminCategory;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

/**
 * The admin sidebar, defined once and shared with the layout.
 *
 * Keeping it here rather than in the Blade file means adding a screen is a single
 * line, and the "which nav item is active" logic stays out of the view.
 */
final class AdminNavServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        View::composer('admin.layout', function ($view): void {
            $view->with('workingCategory', AdminCategory::current());
            $view->with('workingCategoryChoices', AdminCategory::choices());
            $view->with('adminNav', [
                'Content' => [
                    // Generating with AI and importing from Excel are two ways of
                    // filling the same bank, so both hang off the question bank
                    // screen rather than standing beside it in the sidebar. AI
                    // models, in turn, is a setting of the generator and lives on
                    // that screen - a sidebar entry per door made the panel look
                    // like it had three question banks.
                    // An array of patterns, so the item stays lit on the screens
                    // that now hang off it (Str::is accepts a list).
                    ['label' => 'Questions', 'route' => 'admin.questions.index', 'active' => ['admin.questions.*', 'admin.ai.*', 'admin.ai-models.*']],
                    ['label' => 'Question groups', 'route' => 'admin.question-groups.index', 'active' => 'admin.question-groups.*'],
                    ['label' => 'Daily quiz', 'route' => 'admin.daily-quiz.index', 'active' => 'admin.daily-quiz.*'],
                    ['label' => 'Classes', 'route' => 'admin.grades.index', 'active' => 'admin.grades.*'],
                    ['label' => 'Subjects', 'route' => 'admin.subjects.index', 'active' => 'admin.subjects.*'],
                    ['label' => 'Topics', 'route' => 'admin.topics.index', 'active' => 'admin.topics.*'],
                    ['label' => 'Exam categories', 'route' => 'admin.exam-categories.index', 'active' => 'admin.exam-categories.*'],
                    // The only thing here a student sees that is not a question.
                    ['label' => 'Home banners', 'route' => 'admin.banners.index', 'active' => 'admin.banners.*'],
                ],
                'Schools' => [
                    ['label' => 'Schools', 'route' => 'admin.schools.index', 'active' => 'admin.schools.*'],
                    ['label' => 'States', 'route' => 'admin.states.index', 'active' => 'admin.states.*'],
                    ['label' => 'Districts', 'route' => 'admin.districts.index', 'active' => 'admin.districts.*'],
                    ['label' => 'Sub districts', 'route' => 'admin.sub-districts.index', 'active' => 'admin.sub-districts.*'],
                ],
                'Students' => [
                    ['label' => 'Students', 'route' => 'admin.users.index', 'active' => 'admin.users.*'],
                    ['label' => 'Help desk', 'route' => 'admin.support.index', 'active' => 'admin.support.*', 'badge' => fn (): int => SupportTicket::query()->where('unread_by_admin', true)->whereIn('status', ['new', 'in_progress'])->count()],
                ],
                'Reports' => [
                    ['label' => 'Question bank counts', 'route' => 'admin.reports.question-bank', 'active' => 'admin.reports.question-bank'],
                    ['label' => 'Leaderboards', 'route' => 'admin.reports.leaderboards', 'active' => 'admin.reports.leaderboards'],
                    ['label' => 'Subject activity', 'route' => 'admin.reports.subjects', 'active' => 'admin.reports.subjects'],
                    ['label' => 'School activity', 'route' => 'admin.reports.schools', 'active' => 'admin.reports.schools'],
                    ['label' => 'Question quality', 'route' => 'admin.reports.question-quality', 'active' => 'admin.reports.question-quality'],
                ],
                'Selling' => [
                    ['label' => 'Subscriptions', 'route' => 'admin.subscriptions.index', 'active' => 'admin.subscriptions.*', 'can' => ['manage-records', Subscription::class]],
                    ['label' => 'Plans', 'route' => 'admin.plans.index', 'active' => 'admin.plans.*', 'can' => ['manage-records', Plan::class]],
                    ['label' => 'Prices', 'route' => 'admin.plan-prices.index', 'active' => 'admin.plan-prices.*', 'can' => ['manage-records', PlanPrice::class]],
                ],
                'Gamification' => [
                    ['label' => 'Levels', 'route' => 'admin.levels.index', 'active' => 'admin.levels.*'],
                    ['label' => 'Badges', 'route' => 'admin.badges.index', 'active' => 'admin.badges.*'],
                    ['label' => 'Rewards', 'route' => 'admin.rewards.index', 'active' => 'admin.rewards.*'],
                ],
                'System' => [
                    ['label' => 'Settings', 'route' => 'admin.settings.index', 'active' => 'admin.settings.*', 'can' => 'manage-settings'],
                    ['label' => 'WhatsApp', 'route' => 'admin.whatsapp.show', 'active' => 'admin.whatsapp.*', 'can' => 'manage-settings'],
                    ['label' => 'Push notifications', 'route' => 'admin.push.index', 'active' => 'admin.push.*', 'can' => 'manage-settings'],
                    // Open to every panel user: each manages their own assistants.
                    ['label' => 'AI connectors', 'route' => 'admin.mcp.index', 'active' => 'admin.mcp.*'],
                ],
            ]);
        });
    }
}
