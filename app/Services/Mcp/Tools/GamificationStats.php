<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Models\Level;
use App\Models\Reward;
use App\Services\Mcp\McpContext;
use App\Services\Reports\JourneyOverview;
use App\Services\Reports\RewardOverview;

/** The summaries on the panel's Levels and Rewards screens. */
final class GamificationStats extends Tool
{
    public function __construct(
        private readonly JourneyOverview $journey,
        private readonly RewardOverview $rewards,
    ) {}

    public function name(): string
    {
        return 'gamification_stats';
    }

    public function title(): string
    {
        return 'How students are doing on levels and rewards';
    }

    public function description(): string
    {
        return 'Counts only, no names. Levels: how many students of one exam category stand on each level, the average level, how many are at or past the last one, and the questions pinned to each. Rewards (shared by every category): the length and coins of the daily run, claims today and per day for the last '.RewardOverview::DAYS.' days, coins paid, and claims per reward. Use it to see where students stall or whether the daily reward is used.';
    }

    public function inputSchema(): array
    {
        return self::schema([
            'exam_category_id' => ['type' => 'integer', 'description' => 'Whose levels to count (default: the first, LSS). Rewards are the same for all.'],
        ]);
    }

    public function handle(array $args, McpContext $context): array
    {
        $this->refuseUnknown($args);
        $category = $this->examCategoryId($args);

        $journey = $this->journey->summary($category);
        $pinned = $this->journey->pinnedQuestions();
        $levels = Level::query()->inExamCategory($category)->orderBy('level_number')->get();
        $top = (int) $levels->max('level_number');

        $rewards = $this->rewards->summary();
        $totals = $rewards['rewards'];

        return [
            'exam_category_id' => $category,
            'levels' => [
                'levels_set_up' => $journey['journey']['levels'],
                'students' => $journey['journey']['students'],
                'average_level' => $journey['journey']['average'],
                'students_at_or_past_last_level' => $journey['journey']['at_top'],
                'xp_for_last_level' => $journey['journey']['top_xp'],
                'xp_per_answer' => ['right' => (int) config('quiz.xp.correct'), 'wrong' => (int) config('quiz.xp.wrong')],
                'by_level' => $levels->map(fn (Level $level): array => [
                    'level_number' => $level->level_number,
                    'xp_required' => $level->xp_required,
                    'students' => $journey['studentsAt']->get($level->level_number, 0),
                    'questions_pinned' => $pinned->get($level->id, 0),
                ])->all(),
                'students_past_last_level' => $levels->isEmpty()
                    ? 0
                    : (int) $journey['studentsAt']->filter(fn (int $n, int $level): bool => $level > $top)->sum(),
            ],
            'rewards' => [
                'daily_run_days' => $totals['run_days'],
                'coins_per_full_run' => $totals['run_coins'],
                'claims_today' => $totals['claims_today'],
                'days_counted' => RewardOverview::DAYS,
                'claims' => $totals['claims_recent'],
                'coins_paid' => $totals['coins_recent'],
                'students_claiming' => $totals['students_recent'],
                'claims_by_day' => array_column($rewards['claimsByDay'], 'value', 'label'),
                'by_reward' => Reward::query()->orderBy('type')->orderBy('day_index')->get()
                    ->map(function (Reward $reward) use ($rewards): array {
                        $claims = $rewards['perReward']->get($reward->id);

                        return [
                            'id' => $reward->id,
                            'type' => $reward->type->value,
                            'day_index' => $reward->day_index,
                            'coins' => (int) ($reward->payload['coins'] ?? 0),
                            'is_active' => $reward->is_active,
                            'claims_recent' => (int) $claims?->getAttribute('recent'),
                            'claims_all_time' => (int) $claims?->getAttribute('total'),
                            'last_claimed' => $claims?->getAttribute('last_claimed'),
                        ];
                    })->all(),
            ],
        ];
    }
}
