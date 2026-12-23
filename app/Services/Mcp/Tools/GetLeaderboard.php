<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Enums\RankPeriod;
use App\Enums\RankScope;
use App\Models\ExamCategory;
use App\Models\LeaderboardEntry;
use App\Models\Subject;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\QuestionPresenter;
use App\Services\Mcp\ToolError;
use App\Services\Reports\LeaderboardReport;
use App\Support\PeriodKey;

/** Reports -> Leaderboards, with exactly the columns that screen shows. */
final class GetLeaderboard extends Tool
{
    private const PER_PAGE = 50;

    private const MAX_AREAS = 100;

    public function __construct(private readonly LeaderboardReport $report) {}

    public function name(): string
    {
        return 'get_leaderboard';
    }

    public function title(): string
    {
        return 'Read a leaderboard';
    }

    public function description(): string
    {
        return 'One leaderboard as the panel\'s report shows it: a summary, then the places in order with each student\'s name, class, school, points, questions answered and accuracy. Each exam category has its own boards. A scoped board (school, district…) is one board per area, each ranked from 1: without area_id every area is listed together and `areas` gives their ids. These are children\'s names - use them only for what the user asked. Boards are rebuilt on a schedule (last_rebuilt).';
    }

    public function inputSchema(): array
    {
        return self::schema([
            'exam_category_id' => ['type' => 'integer', 'description' => 'Default: the first, LSS.'],
            'scope' => ['type' => 'string', 'enum' => RankScope::values(), 'description' => 'Who is ranked against whom. Default state, as the app opens on.'],
            'area_id' => ['type' => 'integer', 'description' => 'One school, district… from `areas`. Not for overall.'],
            'area_search' => ['type' => 'string', 'description' => 'Only list `areas` whose name contains this, to find an area_id.'],
            'period' => ['type' => 'string', 'enum' => RankPeriod::values(), 'description' => 'Default all_time.'],
            'period_key' => ['type' => 'string', 'description' => 'An earlier period: daily 2026-07-28, weekly 2026-W31, monthly 2026-07, yearly 2026. Default: the current one.'],
            'subject_id' => ['type' => 'integer', 'description' => 'One subject\'s board. Default: all subjects.'],
            'page' => ['type' => 'integer', 'minimum' => 1, 'description' => self::PER_PAGE.' places a page.'],
        ]);
    }

    public function handle(array $args, McpContext $context): array
    {
        $this->refuseUnknown($args);

        $categoryId = ExamCategory::boardId($this->examCategoryId($args));
        $scope = RankScope::from($this->choice($args, 'scope', RankScope::values(), RankScope::State->value));
        $period = RankPeriod::from($this->choice($args, 'period', RankPeriod::values(), RankPeriod::AllTime->value));
        $asked = $args['period_key'] ?? null;
        $periodKey = is_string($asked) && $asked !== '' ? $asked : PeriodKey::for($period);
        $subjectId = (int) ($args['subject_id'] ?? 0);

        if ($subjectId !== 0 && ! Subject::query()->inExamCategory($categoryId)->whereKey($subjectId)->exists()) {
            throw new ToolError('That subject is not one of this exam category\'s. See list_lookups.');
        }

        if ($scope === RankScope::Overall && isset($args['area_id'])) {
            throw new ToolError('The overall board has no areas. Leave out area_id, or choose another scope.');
        }

        ['board' => $board, 'scopeId' => $areaId, 'areas' => $areas] = $this->report->open(
            $scope, $period, $periodKey, $categoryId, $subjectId, (int) ($args['area_id'] ?? 0),
        );

        $summary = $this->report->summary($board, $scope, $period, $subjectId, $categoryId, $areaId);
        $places = (clone $board)
            ->with(['student.grade', 'student.school'])
            ->orderBy('scope_id')->orderBy('rank')->orderBy('student_id')
            ->paginate(self::PER_PAGE, page: max(1, (int) ($args['page'] ?? 1)));

        $search = trim((string) ($args['area_search'] ?? ''));
        $listed = $search === '' ? $areas : array_filter($areas, fn (string $name): bool => mb_stripos($name, $search) !== false);

        return [
            'exam_category_id' => $categoryId,
            'scope' => $scope->value,
            'area' => $areaId === 0 ? null : ['id' => $areaId, 'name' => $areas[$areaId] ?? null],
            'period' => $period->value,
            'period_key' => $periodKey,
            'subject_id' => $subjectId === 0 ? null : $subjectId,
            'summary' => [
                'students' => $summary['board']['students'],
                'top_points' => $summary['board']['top'],
                'average_points' => $summary['board']['average'],
                'average_accuracy' => $summary['board']['accuracy'],
                'last_rebuilt' => QuestionPresenter::date($summary['board']['updated_at']),
                'next_rebuild' => QuestionPresenter::date($summary['board']['next_update_at']) ?? 'within a minute',
            ],
            ...($places->total() === 0 ? ['note' => 'Nobody is on this board. Check the period_key and area_id, or it has not been built yet.'] : []),
            'places' => array_map(fn (LeaderboardEntry $e): array => [
                ...($summary['single'] ? [] : ['area_id' => $e->scope_id, 'area' => $summary['areaNames'][$e->scope_id] ?? null]),
                'rank' => $e->rank,
                'student' => $e->student?->name,
                'class' => $e->student?->grade?->number,
                'school' => $e->student?->school?->name_en,
                'points' => $e->points,
                'answered' => $e->answered,
                'accuracy' => (float) $e->accuracy,
            ], $places->items()),
            'total' => $places->total(),
            'page' => $places->currentPage(),
            'pages' => $places->lastPage(),
            ...($scope === RankScope::Overall ? [] : [
                'areas_found' => count($listed),
                'areas' => array_map(
                    fn (int $id, string $name): array => ['id' => $id, 'name' => $name],
                    array_slice(array_keys($listed), 0, self::MAX_AREAS),
                    array_slice(array_values($listed), 0, self::MAX_AREAS),
                ),
            ]),
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @param  array<int, string>  $allowed
     */
    private function choice(array $args, string $key, array $allowed, string $default): string
    {
        $value = $args[$key] ?? $default;

        // The panel falls back to its default board; an assistant would then
        // report on a board nobody asked for.
        return in_array($value, $allowed, true)
            ? $value
            : throw new ToolError("`{$key}` must be one of: ".implode(', ', $allowed).'.');
    }
}
