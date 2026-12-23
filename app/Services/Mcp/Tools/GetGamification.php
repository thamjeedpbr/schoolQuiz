<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Models\Badge;
use App\Models\Level;
use App\Models\Reward;
use App\Services\Mcp\ContentPresenter;
use App\Services\Mcp\McpContext;
use App\Support\AppSettings;
use Illuminate\Database\Eloquent\Builder;

final class GetGamification extends Tool
{
    public function name(): string
    {
        return 'get_gamification';
    }

    public function title(): string
    {
        return 'See levels, badges and rewards';
    }

    public function description(): string
    {
        return 'The level ladder (XP per level, one ladder per exam category, and what each level after the last one costs), every badge with its requirement and how many students earned it, and the rewards with their coins, switched-off ones included. Read it before save_level, save_badge or save_reward.';
    }

    public function inputSchema(): array
    {
        return self::schema([
            'exam_category_id' => ['type' => 'integer', 'description' => 'Only this exam category\'s levels. Badges and rewards are shared by all.'],
        ]);
    }

    public function handle(array $args, McpContext $context): array
    {
        $category = isset($args['exam_category_id']) ? (int) $args['exam_category_id'] : null;

        return [
            'xp_after_last_level' => AppSettings::levelEndlessStep(),
            'levels' => Level::query()
                ->when($category !== null, fn (Builder $q) => $q->inExamCategory($category))
                ->orderBy('exam_category_id')->orderBy('level_number')->get()
                ->map(ContentPresenter::present(...))->all(),
            'badges' => Badge::query()
                ->with('media')
                ->withCount(['students as earned_by' => fn (Builder $q) => $q->whereNotNull('badge_student.earned_at')])
                ->ordered()->get()
                ->map(fn (Badge $b): array => [...ContentPresenter::present($b), 'earned_by_students' => (int) $b->getAttribute('earned_by')])->all(),
            'rewards' => Reward::query()->with('media')->orderBy('type')->orderBy('day_index')->get()
                ->map(ContentPresenter::present(...))->all(),
        ];
    }
}
